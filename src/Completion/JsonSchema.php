<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Completion;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The shape of the answer. Models that support structured output get it as is;
 * the rest get it as text inside the prompt (see PromptedJson).
 */
final readonly class JsonSchema
{
    /**
     * @param non-empty-string $name a short identifier, [a-zA-Z0-9_-]
     * @param array<string, mixed> $schema JSON Schema of an object
     */
    public function __construct(
        public string $name,
        public array $schema,
    ) {
    }

    public function toJson(): string
    {
        return json_encode($this->schema, JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }
}
