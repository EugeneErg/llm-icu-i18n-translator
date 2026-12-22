<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceMessage;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceText;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationRequest;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationResult;
use EugeneErg\IcuI18nTranslator\MessageTranslatorInterface;
use EugeneErg\IcuI18nTranslator\TranslatorInterface;
use EugeneErg\IcuI18nTranslator\ValueObjects\Translated;
use EugeneErg\LlmIcuI18nTranslator\Completion\PromptedJson;
use EugeneErg\LlmIcuI18nTranslator\Completion\StructuredCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\UntranslatableTextException;
use EugeneErg\LlmIcuI18nTranslator\Translation\MessageCheck;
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
 * again on its own, and only if that fails too it is among the failures — so the
 * translator's ProviderChain asks the next provider for it. When the model stops
 * answering midway (a quota), what it translated is kept.
 *
 * Whole ICU messages (files, translateMessage()) go the same way: one request per
 * chunk, every plural form of the target language at once. An answer that is not
 * a valid ICU message, or has a mistake a model can mend (MessageCheck), is asked
 * again once, with the mistake named; what still fails is left out, and the
 * translator checks the rest against the original and falls back to its variants.
 */
final readonly class LlmTranslator implements MessageTranslatorInterface, TranslatorInterface
{
    private Prompts $prompts;

    private MessageCheck $check;

    /**
     * @var list<string>|null
     */
    private array|null $languages;

    /**
     * @param list<string>|null $locales languages the model may translate between; null means any
     * @param string $instructions added to the prompt: tone, form of address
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
        $this->check = new MessageCheck();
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
     * @throws TransportException the model could not be asked at all
     */
    public function translate(TranslationRequest $request): TranslationResult
    {
        $translated = [];
        $unchanged = [];
        $failures = [];
        $texts = [];

        foreach ($request->texts as $index => $text) {
            try {
                if (PatternCodec::hasWords($text->pattern)) {
                    $texts[$index] = PatternCodec::encode($text->pattern);
                } else {
                    $unchanged[$index] = new Translated($text->pattern);
                }
            } catch (UntranslatableTextException $exception) {
                $failures[$index] = $exception;
            }
        }

        // a language is detected for a text on its own: those of one request may be different
        foreach ($request->fromLocale === null ? array_chunk($texts, 1, true) : $this->chunks($texts) as $chunk) {
            try {
                $result = $request->fromLocale === null
                    ? $this->detect($chunk, $request->texts, $request->toLocale)
                    : $this->translateChunk($chunk, $request->texts, $request->fromLocale, $request->toLocale);
            } catch (TransportException $exception) {
                if ($translated === []) {
                    throw $exception;
                }

                // out of the quota, say: what is translated is kept, the rest is not worth asking
                $failures += array_map(static fn (): TransportException => $exception, array_diff_key($texts, $translated));

                break;
            }

            $translated += $result->translated;
            $failures += $result->failures;
        }

        return new TranslationResult($translated + $unchanged, $failures);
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

            $wrong = [];

            try {
                $answers = $this->askMessages($batch, $fromLocale, $toLocale, $wrong);
                $result += $answers;
                $again = array_diff_key($batch, $answers) + array_intersect_key($batch, $wrong);

                if ($again !== []) {
                    // asked once more, only for what is missing or has a mistake, and told of it: a bad answer must not
                    // cost the rest. A translation whose mistake stays is the translator's to judge
                    $still = [];
                    $mended = $this->askMessages($again, $fromLocale, $toLocale, $still, $wrong);
                    $result = array_replace($result, array_diff_key($mended, array_intersect_key($still, $result)));
                }
            } catch (TransportException $exception) {
                if ($result === []) {
                    throw $exception;
                }

                break; // what is translated is kept, the rest is left to the next provider
            }
        }

        return $result;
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
     * @param array<int, string> $texts one, by its number
     * @param array<int, SourceText> $sources
     *
     * @throws TransportException
     */
    private function detect(array $texts, array $sources, string $toLocale): TranslationResult
    {
        $translated = [];
        $failures = [];

        foreach ($texts as $index => $text) {
            try {
                $answer = $this->model->completeJson($this->prompts->detect($text, $sources[$index], $toLocale), Prompts::detectSchema());

                if (!is_string($answer['translation'] ?? null)) {
                    throw new InvalidResponseException('The answer has no translation.');
                }

                $translated[$index] = new Translated(
                    PatternCodec::decode($answer['translation'], $sources[$index]->pattern),
                    is_string($answer['language'] ?? null) ? self::locale($answer['language']) : null,
                );
            } catch (InvalidResponseException $exception) {
                $failures[$index] = $exception;
            }
        }

        return new TranslationResult($translated, $failures);
    }

    /**
     * @param array<int, string> $texts
     * @param array<int, SourceText> $sources
     *
     * @throws TransportException
     */
    private function translateChunk(array $texts, array $sources, string $fromLocale, string $toLocale): TranslationResult
    {
        $why = [];
        $failures = [];
        $translated = $this->ask($texts, $sources, $fromLocale, $toLocale, $why);

        foreach (array_diff_key($texts, $translated) as $index => $text) {
            // asked again on its own, shown why its translation was not taken: a model mends what it is shown
            $again = [];

            try {
                $retried = $this->ask([$index => $text], $sources, $fromLocale, $toLocale, $again, [$index => $why[$index] ?? 'no translation of it was given.']);
            } catch (TransportException $exception) {
                if ($translated === []) {
                    throw $exception;
                }

                return new TranslationResult($translated, $failures + array_map(
                    static fn (): TransportException => $exception,
                    array_diff_key($texts, $translated),
                ));
            }

            $translated += $retried;

            if ($retried === []) {
                $failures[$index] = self::invalid($text, $again[$index] ?? '');
            }
        }

        return new TranslationResult($translated, $failures);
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
     * @param array<int, SourceText> $sources
     * @param array<int, string> $why
     * @param array<int, string> $rejected why the last translation of a text was not taken
     *
     * @return array<int, Translated>
     *
     * @throws TransportException
     */
    private function ask(array $texts, array $sources, string $fromLocale, string $toLocale, array &$why, array $rejected = []): array
    {
        try {
            $answer = $this->model->completeJson(
                $this->prompts->batch($texts, $sources, $fromLocale, $toLocale, $rejected),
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
                $result[$id] = new Translated(PatternCodec::decode($text, $sources[$id]->pattern));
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
     * @param array<string, array{translation: string, why: string}> $wrong what the model has to mend, of these answers
     * @param array<string, array{translation: string, why: string}> $rejected the same of the last ones
     *
     * @return array<string, string>
     *
     * @throws TransportException
     */
    private function askMessages(array $messages, string $fromLocale, string $toLocale, array &$wrong, array $rejected = []): array
    {
        try {
            $answer = $this->model->completeJson($this->prompts->messages($messages, $fromLocale, $toLocale, $rejected), Prompts::messagesSchema());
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
                unset($result[$id], $wrong[$id]); // two answers for one message: trust neither

                continue;
            }

            $seen[$id] = true;

            if (self::isMessage($message, $toLocale)) {
                $result[$id] = $message;
                $why = $this->check->mistake($messages[$id], $message, $fromLocale, $toLocale);

                if ($why !== null) {
                    $wrong[$id] = ['translation' => $message, 'why' => $why];
                }
            }
        }

        return $result;
    }
}
