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

        // a placeholder is braces: a model that speaks of it before or after the object must not lose the object
        yield 'braces in the words before' => ["The placeholder {{0}} stays as is.\n```json\n{\"a\": \"{b}\"}\n```"];

        yield 'braces in the words after' => ["{\"a\": \"{b}\"}\nNote: {{0}} is code, and } closes nothing."];
    }

    #[Test]
    public function quotesAndBracesInItsStringsAreText(): void
    {
        $this->assertSame(['a' => '"}{"'], (new PromptedJson(new FakeTextModel('{"a": "\\"}{\\""} and more }')))->completeJson(new Prompt('s', 'u'), self::schema()));
    }

    #[Test]
    public function theObjectIsTheOneWithTheKeysTheSchemaRequires(): void
    {
        $schema = new JsonSchema('thing', ['type' => 'object', 'required' => ['a']]);
        $answer = 'For example {"id": 1}; the answer: {"a": "{b}"}';

        $this->assertSame(['a' => '{b}'], (new PromptedJson(new FakeTextModel($answer)))->completeJson(new Prompt('s', 'u'), $schema));
    }

    #[Test]
    public function theFailureSaysWhatTheModelAnswered(): void
    {
        $schema = new JsonSchema('thing', ['type' => 'object', 'required' => ['a']]);

        try {
            (new PromptedJson(new FakeTextModel('{"b": 1} ' . str_repeat('x', 400))))->completeJson(new Prompt('s', 'u'), $schema);
            self::fail('expected an exception');
        } catch (InvalidResponseException $exception) {
            $this->assertSame(
                'The answer is not what was asked: its object has not the keys a. The answer: "{"b": 1} ' . str_repeat('x', 291) . '…"',
                $exception->getMessage(),
            );
        }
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

        yield 'not closed' => ['{"a": "b"'];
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
