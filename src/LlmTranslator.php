<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\BatchTranslatorInterface;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceMessage;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;
use EugeneErg\IcuI18nTranslator\Exceptions\PartialBatchException;
use EugeneErg\IcuI18nTranslator\MessageTranslatorInterface;
use EugeneErg\IcuI18nTranslator\ValueObjects\Translated;
use EugeneErg\LlmIcuI18nTranslator\Completion\PromptedJson;
use EugeneErg\LlmIcuI18nTranslator\Completion\StructuredCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\UntranslatableTextException;
use EugeneErg\LlmIcuI18nTranslator\Translation\PatternCodec;
use EugeneErg\LlmIcuI18nTranslator\Translation\Prompts;
use IntlException;
use Locale;
use MessageFormatter;

use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * A translation provider on top of any language model.
 *
 * Texts of a batch go in one request and come back by id. Every translation is
 * checked (all placeholders kept, nothing empty); a text that fails is asked
 * again on its own, and only if that fails too the call throws — so the
 * translator's ProviderChain can move on to the next provider.
 *
 * Whole ICU messages (files, translateMessage()) go the same way: one request per
 * chunk, every plural form of the target language at once. An answer that is not
 * a valid ICU message is asked again once; what still fails is left out, and the
 * translator checks the rest against the original and falls back to its variants.
 */
final readonly class LlmTranslator implements BatchTranslatorInterface, MessageTranslatorInterface
{
    private Prompts $prompts;

    /**
     * @var list<string>|null
     */
    private array|null $languages;

    /**
     * @param list<string>|null $locales languages the model may translate between; null means any
     * @param string $instructions added to the prompt: tone, form of address, a glossary
     * @param int<1, max> $maxBatchTexts
     * @param int<1, max> $maxBatchCharacters
     */
    public function __construct(
        private StructuredCompletionInterface $model,
        array|null $locales = null,
        string $instructions = '',
        private int $maxBatchTexts = 50,
        private int $maxBatchCharacters = 8000,
    ) {
        $this->prompts = new Prompts($instructions);
        $this->languages = $locales === null ? null : array_values(array_unique(array_map(self::language(...), $locales)));
    }

    /**
     * The primary language of a locale: "pt-BR" -> "pt", "zh_Hant_TW" -> "zh".
     */
    public static function language(string $locale): string
    {
        // canonicalize('') is "en_US_POSIX": an empty locale must not turn into English
        return trim($locale) === '' ? '' : strtolower((string) Locale::getPrimaryLanguage(Locale::canonicalize($locale) ?? ''));
    }

    /**
     * An ICU locale from the BCP 47 code a model gave, or "" if it is not one.
     */
    private static function locale(string $code): string
    {
        if (trim($code) === '') {
            return '';
        }

        $locale = (string) Locale::canonicalize(trim($code));

        return preg_match('/^[a-z]{2,3}(?:_[A-Za-z0-9]+)*$/', $locale) === 1 ? $locale : '';
    }

    private static function isMessage(string $message, string $locale): bool
    {
        try {
            new MessageFormatter($locale, $message);
        } catch (IntlException) {
            return false;
        }

        return trim($message) !== '';
    }

    /**
     * The failure for a text, with why the model's answer was not taken.
     */
    private static function invalid(string $text, string $why): InvalidResponseException
    {
        return new InvalidResponseException("The model gave no valid translation of \"{$text}\"" . ($why === '' ? '.' : ": {$why}"));
    }

    /**
     * @throws InvalidResponseException
     * @throws TransportException
     * @throws UntranslatableTextException
     */
    public function translate(array $pattern, string $fromLocale, string $toLocale, string|null $context = null): array
    {
        return $this->translateBatch([$pattern], $fromLocale, $toLocale, $context)[0];
    }

    /**
     * @throws InvalidResponseException a text, or every text, the model gave no valid translation of
     * @throws PartialBatchException with the texts it translated, when it failed some others
     * @throws TransportException
     * @throws UntranslatableTextException
     */
    public function translateBatch(array $patterns, string $fromLocale, string $toLocale, string|null $context = null): array
    {
        $result = $patterns;
        $texts = [];

        foreach ($patterns as $index => $pattern) {
            if (PatternCodec::hasWords($pattern)) {
                $texts[$index] = PatternCodec::encode($pattern);
            }
        }

        $failed = [];

        foreach ($this->chunks($texts) as $chunk) {
            $why = [];
            $translated = $this->ask($chunk, $patterns, $fromLocale, $toLocale, $context, $why);

            foreach (array_diff_key($chunk, $translated) as $index => $text) {
                // asked again on its own, shown why its translation was not taken: a model mends what it is shown
                $again = [];
                $retried = $this->ask([$index => $text], $patterns, $fromLocale, $toLocale, $context, $again, [$index => $why[$index] ?? 'no translation of it was given.']);

                if ($retried === []) {
                    $failed[$index] = self::invalid($text, $again[$index] ?? '');

                    continue;
                }

                $translated += $retried;
            }

            $result = array_replace($result, $translated);
        }

        if ($failed === []) {
            return array_values($result);
        }

        $failure = $failed[array_key_first($failed)];

        // the others are kept: only the texts it failed go to the next provider
        throw count($failed) === count($patterns) ? $failure : new PartialBatchException(array_diff_key($result, $failed), $failure);
    }

    /**
     * @param array<string, SourceMessage> $messages
     *
     * @return array<string, string>
     *
     * @throws TransportException
     */
    public function translateMessages(array $messages, string $fromLocale, string $toLocale): array
    {
        $result = [];
        $texts = array_map(static fn (SourceMessage $message): string => $message->message, $messages);

        foreach ($this->chunks($texts) as $chunk) {
            $batch = array_intersect_key($messages, $chunk);
            $translated = $this->askMessages($batch, $fromLocale, $toLocale);
            $missing = array_diff_key($batch, $translated);

            if ($missing !== []) {
                // asked once more, only for what is missing: a bad answer must not cost the rest
                $translated += $this->askMessages($missing, $fromLocale, $toLocale);
            }

            $result += $translated;
        }

        return $result;
    }

    /**
     * @throws InvalidResponseException
     * @throws TransportException
     * @throws UntranslatableTextException
     */
    public function translateWithDetect(array $pattern, string $toLocale, string|null $context = null): Translated
    {
        if (!PatternCodec::hasWords($pattern)) {
            return new Translated('', $pattern);
        }

        $answer = $this->model->completeJson(
            $this->prompts->detect(PatternCodec::encode($pattern), $toLocale, $context),
            Prompts::detectSchema(),
        );

        if (!is_string($answer['translation'] ?? null)) {
            throw new InvalidResponseException('The answer has no translation.');
        }

        $language = is_string($answer['language'] ?? null) ? self::locale($answer['language']) : '';

        return new Translated($language, PatternCodec::decode($answer['translation'], $pattern));
    }

    public function canTranslate(string $toLocale, string|null $fromLocale = null): bool
    {
        foreach ([$toLocale, $fromLocale] as $locale) {
            if ($locale !== null && !$this->knows(self::language($locale))) {
                return false;
            }
        }

        return true;
    }

    private function knows(string $language): bool
    {
        if (preg_match('/^[a-z]{2,3}$/', $language) !== 1) {
            return false;
        }

        return $this->languages === null || in_array($language, $this->languages, true);
    }

    /**
     * @template TKey of array-key
     *
     * @param array<TKey, string> $texts
     *
     * @return list<array<TKey, string>>
     */
    private function chunks(array $texts): array
    {
        $chunks = [];
        $chunk = [];
        $length = 0;

        foreach ($texts as $index => $text) {
            $size = mb_strlen($text);

            if ($chunk !== [] && (count($chunk) >= $this->maxBatchTexts || $length + $size > $this->maxBatchCharacters)) {
                $chunks[] = $chunk;
                $chunk = [];
                $length = 0;
            }

            $chunk[$index] = $text;
            $length += $size;
        }

        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * Valid translations of the texts; ids that are missing, duplicated or failed the check are left out, and
     * why they were is put into $why.
     *
     * @param array<int, string> $texts
     * @param list<array<string|Variable>> $patterns
     * @param array<int, string> $why
     * @param array<int, string> $rejected why the last translation of a text was not taken
     *
     * @return array<int, array<string|Variable>>
     *
     * @throws TransportException
     */
    private function ask(array $texts, array $patterns, string $fromLocale, string $toLocale, string|null $context, array &$why, array $rejected = []): array
    {
        try {
            $answer = $this->model->completeJson(
                $this->prompts->batch($texts, $fromLocale, $toLocale, $context, $rejected),
                Prompts::batchSchema(),
            );
        } catch (InvalidResponseException $exception) {
            $why = array_map(static fn (): string => $exception->getMessage(), $texts);

            return [];
        }

        $result = [];
        $seen = [];

        foreach (is_array($answer['translations'] ?? null) ? $answer['translations'] : [] as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            $text = is_array($item) ? ($item['text'] ?? null) : null;

            if (!is_int($id) || !is_string($text) || !isset($texts[$id])) {
                continue;
            }

            if (isset($seen[$id])) {
                unset($result[$id]); // two answers for one text: trust neither
                $why[$id] = 'the answer has two translations of it.';

                continue;
            }

            $seen[$id] = true;

            try {
                $result[$id] = PatternCodec::decode($text, $patterns[$id]);
            } catch (InvalidResponseException $exception) {
                // left out: asked again on its own
                $why[$id] = $exception->getMessage();
            }
        }

        foreach (array_diff_key($texts, $seen) as $id => $text) {
            $why[$id] = 'the answer has no translation under its id ' . $id . '. The answer: ' . PromptedJson::excerpt((string) json_encode($answer, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }

        return $result;
    }

    /**
     * Answers that are ICU messages, by id; ids that are missing, duplicated or not a message are left out.
     *
     * @param array<string, SourceMessage> $messages
     *
     * @return array<string, string>
     *
     * @throws TransportException
     */
    private function askMessages(array $messages, string $fromLocale, string $toLocale): array
    {
        try {
            $answer = $this->model->completeJson($this->prompts->messages($messages, $fromLocale, $toLocale), Prompts::messagesSchema());
        } catch (InvalidResponseException) {
            return [];
        }

        $result = [];
        $seen = [];

        foreach (is_array($answer['translations'] ?? null) ? $answer['translations'] : [] as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            $message = is_array($item) ? ($item['message'] ?? null) : null;

            if (!is_string($id) || !is_string($message) || !isset($messages[$id])) {
                continue;
            }

            if (isset($seen[$id])) {
                unset($result[$id]); // two answers for one message: trust neither

                continue;
            }

            $seen[$id] = true;

            if (self::isMessage($message, $toLocale)) {
                $result[$id] = $message;
            }
        }

        return $result;
    }
}
