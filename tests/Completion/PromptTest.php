<?php

declare(strict_types=1);

namespace Tests\Completion;

use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class PromptTest extends TestCase
{
    #[Test]
    public function aPromptBecomesOneText(): void
    {
        $this->assertSame("rules\n\ntask", (new Prompt('rules', 'task'))->toText());
        $this->assertSame('task', (new Prompt('', 'task'))->toText());
    }

    #[Test]
    public function aSchemaIsReadableJson(): void
    {
        $this->assertSame("{\n    \"type\": \"string\",\n    \"description\": \"слово/word\"\n}", (new JsonSchema('s', ['type' => 'string', 'description' => 'слово/word']))->toJson());
    }
}
