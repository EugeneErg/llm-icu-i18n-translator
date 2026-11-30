<?php

declare(strict_types=1);

namespace Tests\Completion;

use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Completion\PromptedJson;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeTextModel;

/**
 * @internal
 */
final class PromptedJsonTest extends TestCase
{
    private static function schema(): JsonSchema
    {
        return new JsonSchema('thing', ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]);
    }

    #[DataProvider('provideTheObjectIsTakenOutOfTheAnswerCases')]
    #[Test]
    public function theObjectIsTakenOutOfTheAnswer(string $answer): void
    {
        $this->assertSame(['a' => '{b}'], (new PromptedJson(new FakeTextModel($answer)))->completeJson(new Prompt('s', 'u'), self::schema()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTheObjectIsTakenOutOfTheAnswerCases(): iterable
    {
        yield 'bare' => ['{"a": "{b}"}'];

        yield 'code fence' => ["```json\n{\"a\": \"{b}\"}\n```"];

        yield 'words around' => ["Sure! Here it is:\n{\"a\": \"{b}\"}\nHope it helps."];
    }

    #[DataProvider('provideAnAnswerWithoutAnObjectFailsCases')]
    #[Test]
    public function anAnswerWithoutAnObjectFails(string $answer): void
    {
        $this->expectException(InvalidResponseException::class);

        (new PromptedJson(new FakeTextModel($answer)))->completeJson(new Prompt('s', 'u'), self::schema());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnAnswerWithoutAnObjectFailsCases(): iterable
    {
        yield 'no object' => ['I cannot help with that.'];

        yield 'reversed braces' => ['} oops {'];

        yield 'not json' => ['{a: 1}'];
    }

    #[Test]
    public function theSchemaGoesIntoThePrompt(): void
    {
        $model = new FakeTextModel('{}');

        (new PromptedJson($model))->completeJson(new Prompt('system', 'task'), self::schema());

        $this->assertNotNull($model->prompt);
        $this->assertSame('system', $model->prompt->system);
        $this->assertStringStartsWith("task\n\nAnswer with one JSON object only", $model->prompt->user);
        $this->assertStringContainsString(self::schema()->toJson(), $model->prompt->user);
    }
}
