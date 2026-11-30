<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Translation;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\UntranslatableTextException;

use function is_string;

use const PREG_SPLIT_DELIM_CAPTURE;

/**
 * Turns a pattern into the text a model sees (variables become {{0}}) and the
 * model's answer back into a pattern, checking that every placeholder survived.
 *
 * The model never sees ICU syntax, so it cannot break it; and since the check is
 * exact (same placeholders, as many times), a translation either keeps them all or
 * is rejected.
 */
final class PatternCodec
{
    private const PLACEHOLDER = '/\\{\\{(\\d+)\\}\\}/';

    /**
     * @param array<string|Variable> $pattern
     *
     * @throws UntranslatableTextException the text already contains {{N}}, it could not be told from a variable
     */
    public static function encode(array $pattern): string
    {
        $text = '';

        foreach ($pattern as $part) {
            if ($part instanceof Variable) {
                $text .= '{{' . $part->value . '}}';
            } elseif (preg_match(self::PLACEHOLDER, $part) === 1) {
                throw new UntranslatableTextException("The text contains a placeholder-like token: {$part}");
            } else {
                $text .= $part;
            }
        }

        return $text;
    }

    /**
     * Whether a model is needed at all: a text of variables, spaces, digits and
     * punctuation stays as it is in every language.
     *
     * @param array<string|Variable> $pattern
     */
    public static function hasWords(array $pattern): bool
    {
        foreach ($pattern as $part) {
            if (is_string($part) && preg_match('/\\p{L}/u', $part) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string|Variable> $source
     *
     * @return array<string|Variable>
     *
     * @throws InvalidResponseException placeholders were lost, added or changed
     */
    public static function decode(string $translation, array $source): array
    {
        $original = self::encode($source);

        if (trim($translation) === '') {
            throw new InvalidResponseException('The translation is empty.');
        }

        // models drop leading and trailing spaces; they belong to the source layout
        preg_match('/\\A(\\s*).*?(\\s*)\\z/su', $original, $space);
        $translation = ($space[1] ?? '') . trim($translation) . ($space[2] ?? '');

        if (self::placeholders($translation) !== self::placeholders($original)) {
            throw new InvalidResponseException("The placeholders of \"{$original}\" were changed in \"{$translation}\".");
        }

        $parts = preg_split(self::PLACEHOLDER, $translation, -1, PREG_SPLIT_DELIM_CAPTURE);
        $result = [];

        foreach ($parts === false ? [] : $parts as $position => $part) {
            if ($position % 2 === 1) {
                $result[] = new Variable((int) $part);
            } elseif ($part !== '') {
                $result[] = $part;
            }
        }

        return $result;
    }

    /**
     * @return array<int, int> placeholder number => how many times
     */
    private static function placeholders(string $text): array
    {
        preg_match_all(self::PLACEHOLDER, $text, $matches);
        $counts = array_count_values(array_map('intval', $matches[1]));
        ksort($counts);

        return $counts;
    }
}
