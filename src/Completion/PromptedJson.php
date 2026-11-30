<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Completion;

use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use JsonException;

use function is_array;

use const JSON_THROW_ON_ERROR;

/**
 * Structured output for a model that only writes text: the schema goes into the
 * prompt, and the JSON object is taken out of the answer (code fences and words
 * around it are dropped).
 */
final readonly class PromptedJson implements StructuredCompletionInterface
{
    public function __construct(private TextCompletionInterface $model)
    {
    }

    public function completeJson(Prompt $prompt, JsonSchema $schema): array
    {
        $answer = $this->model->completeText(new Prompt(
            $prompt->system,
            $prompt->user . "\n\nAnswer with one JSON object only, without any other text, matching this JSON Schema:\n" . $schema->toJson(),
        ));
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');

        if ($start === false || $end === false || $end < $start) {
            throw new InvalidResponseException('The answer has no JSON object.');
        }

        try {
            $decoded = json_decode(substr($answer, $start, $end - $start + 1), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidResponseException('The answer is not valid JSON: ' . $exception->getMessage(), previous: $exception);
        }

        if (!is_array($decoded)) {
            throw new InvalidResponseException('The answer is not a JSON object.'); // @codeCoverageIgnore
        }

        return $decoded;
    }
}
