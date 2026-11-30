<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\BatchTranslatorInterface;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;
use EugeneErg\IcuI18nTranslator\ValueObjects\Translated;
use EugeneErg\LlmIcuI18nTranslator\Completion\StructuredCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\UntranslatableTextException;
use EugeneErg\LlmIcuI18nTranslator\Translation\PatternCodec;
use EugeneErg\LlmIcuI18nTranslator\Translation\Prompts;
use Locale;

use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

/**
 * A translation provider on top of any language model.
 *
 * Texts of a batch go in one request and come back by id. Every translation is
 * checked (all placeholders kept, nothing empty); a text that fails is asked
 * again on its own, and only if that fails too the call throws — so the
 * translator's ProviderChain can move on to the next provider.
 */
final readonly class LlmTranslator implements BatchTranslatorInterface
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
     * @throws InvalidResponseException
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

        foreach ($this->chunks($texts) as $chunk) {
            $translated = $this->ask($chunk, $patterns, $fromLocale, $toLocale, $context);

            foreach (array_diff_key($chunk, $translated) as $index => $text) {
                if (count($chunk) === 1) {
                    throw new InvalidResponseException("The model gave no valid translation of \"{$text}\".");
                }

                // asked again on its own: one bad item must not cost the whole batch
                $retried = $this->ask([$index => $text], $patterns, $fromLocale, $toLocale, $context);

                if ($retried === []) {
                    throw new InvalidResponseException("The model gave no valid translation of \"{$text}\".");
                }

                $translated += $retried;
            }

            $result = array_replace($result, $translated);
        }

        return array_values($result);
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
     * @param array<int, string> $texts
     *
     * @return list<array<int, string>>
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
     * Valid translations of the texts; ids that are missing, duplicated or failed the check are left out.
     *
     * @param array<int, string> $texts
     * @param list<array<string|Variable>> $patterns
     *
     * @return array<int, array<string|Variable>>
     *
     * @throws TransportException
     */
    private function ask(array $texts, array $patterns, string $fromLocale, string $toLocale, string|null $context): array
    {
        try {
            $answer = $this->model->completeJson(
                $this->prompts->batch($texts, $fromLocale, $toLocale, $context),
                Prompts::batchSchema(),
            );
        } catch (InvalidResponseException) {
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

                continue;
            }

            $seen[$id] = true;

            try {
                $result[$id] = PatternCodec::decode($text, $patterns[$id]);
            } catch (InvalidResponseException) {
                // left out: asked again on its own
            }
        }

        return $result;
    }
}
