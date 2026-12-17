<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Completion;

use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use JsonException;

use function is_array;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * Structured output for a model that only writes text: the schema goes into the
 * prompt, and the JSON object is taken out of the answer — the first object in it
 * that is JSON and has the keys the schema requires. Code fences and words around
 * it are dropped, braces in those words too: a model that says "{{0}} stays as is"
 * before its object must not lose the object.
 */
final readonly class PromptedJson implements StructuredCompletionInterface
{
    public function __construct(private TextCompletionInterface $model)
    {
    }

    /**
     * What the answer was, for an error: a model that fails is understood by what it said.
     */
    public static function excerpt(string $answer): string
    {
        $answer = trim($answer);

        return '"' . (mb_strlen($answer) > 300 ? mb_substr($answer, 0, 300) . '…' : $answer) . '"';
    }

    /**
     * The end of the JSON value that starts with "{" at $start: the brace that closes it, strings skipped.
     */
    private static function end(string $text, int $start): int|null
    {
        $depth = 0;
        $string = false;
        $length = strlen($text);

        for ($position = $start; $position < $length; ++$position) {
            $char = $text[$position];

            if ($string) {
                if ($char === '\\') {
                    ++$position;
                } elseif ($char === '"') {
                    $string = false;
                }

                continue;
            }

            if ($char === '"') {
                $string = true;
            } elseif ($char === '{') {
                ++$depth;
            } elseif ($char === '}' && --$depth === 0) {
                return $position;
            }
        }

        return null;
    }

    public function completeJson(Prompt $prompt, JsonSchema $schema): array
    {
        $answer = $this->model->completeText(new Prompt(
            $prompt->system,
            $prompt->user . "\n\nAnswer with one JSON object only, without any other text, matching this JSON Schema:\n" . $schema->toJson(),
        ));
        $required = array_values(array_filter(
            is_array($schema->schema['required'] ?? null) ? $schema->schema['required'] : [],
            is_string(...),
        ));
        $error = 'it has no JSON object';
        $offset = 0;

        while (($start = strpos($answer, '{', $offset)) !== false) {
            $offset = $start + 1;
            $end = self::end($answer, $start);

            if ($end === null) {
                break;
            }

            try {
                $decoded = json_decode(substr($answer, $start, $end - $start + 1), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                $error = 'its object is not valid JSON: ' . $exception->getMessage();

                continue;
            }

            if (is_array($decoded) && array_diff($required, array_keys($decoded)) === []) {
                return $decoded;
            }

            $error = 'its object has not the keys ' . implode(', ', $required);
        }

        throw new InvalidResponseException('The answer is not what was asked: ' . $error . '. The answer: ' . self::excerpt($answer));
    }
}
