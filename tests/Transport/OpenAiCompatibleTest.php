<?php

declare(strict_types=1);

namespace Tests\Transport;

use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Http\HttpJsonClient;
use EugeneErg\LlmIcuI18nTranslator\Http\RetryPolicy;
use EugeneErg\LlmIcuI18nTranslator\Transport\OpenAiCompatible;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeHttpClient;

/**
 * @internal
 */
final class OpenAiCompatibleTest extends TestCase
{
    /**
     * @return array<mixed>
     */
    private static function answer(string $content): array
    {
        return ['choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']]];
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function transport(FakeHttpClient $http, string|null $apiKey = null, array $options = []): OpenAiCompatible
    {
        $factory = new Psr17Factory();

        return new OpenAiCompatible(
            new HttpJsonClient($http, $factory, $factory, RetryPolicy::none()),
            'https://api.test/v1/',
            'gpt-test',
            $apiKey,
            $options,
        );
    }

    #[Test]
    public function structuredRequestSendsTheSchema(): void
    {
        $http = new FakeHttpClient([FakeHttpClient::json(self::answer('{"a":"b"}'))]);

        $result = self::transport($http, apiKey: 'sk-1', options: ['temperature' => 0])
            ->completeJson(new Prompt('rules', 'task'), new JsonSchema('thing', ['type' => 'object']));

        $this->assertSame(['a' => 'b'], $result);
        $this->assertSame('https://api.test/v1/chat/completions', (string) $http->requests[0]->getUri());
        $this->assertSame('Bearer sk-1', $http->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame([
            'model' => 'gpt-test',
            'messages' => [['role' => 'system', 'content' => 'rules'], ['role' => 'user', 'content' => 'task']],
            'temperature' => 0,
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'thing', 'schema' => ['type' => 'object'], 'strict' => true],
            ],
        ], $http->body());
    }

    #[Test]
    public function textRequestHasNoFormatAndNoKeyForLocalServers(): void
    {
        $http = new FakeHttpClient([FakeHttpClient::json(self::answer('Привет'))]);

        $this->assertSame('Привет', self::transport($http)->completeText(new Prompt('', 'Hi')));
        $this->assertFalse($http->requests[0]->hasHeader('Authorization'));
        $this->assertSame(['model' => 'gpt-test', 'messages' => [['role' => 'user', 'content' => 'Hi']]], $http->body());
    }

    /**
     * @param array<mixed> $answer
     */
    #[DataProvider('provideBadAnswersAreInvalidResponsesCases')]
    #[Test]
    public function badAnswersAreInvalidResponses(array $answer, string $message): void
    {
        $this->expectException(InvalidResponseException::class);
        $this->expectExceptionMessage($message);

        self::transport(new FakeHttpClient([FakeHttpClient::json($answer)]))->completeJson(new Prompt('', 'x'), new JsonSchema('t', []));
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function provideBadAnswersAreInvalidResponsesCases(): iterable
    {
        yield 'refusal' => [['choices' => [['message' => ['content' => null, 'refusal' => 'No.']]]], 'The model refused: No.'];

        yield 'no choices' => [['error' => 'x'], 'no message content'];

        yield 'cut off' => [['choices' => [['message' => ['content' => '{"a":'], 'finish_reason' => 'length']]], 'cut off by the token limit'];

        yield 'not json' => [self::answer('{"a":'), 'invalid JSON'];

        yield 'scalar' => [self::answer('42'), 'JSON scalar'];
    }
}
