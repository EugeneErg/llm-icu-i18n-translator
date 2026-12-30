<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Transport;

use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Completion\StructuredCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Completion\TextCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Http\HttpJsonClient;
use JsonException;
use SensitiveParameter;

use function is_array;
use function is_scalar;
use function is_string;
use function json_encode;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The Chat Completions API: OpenAI and every server that copies it — OpenRouter,
 * DeepSeek, Mistral, and local ones (Ollama, LM Studio, vLLM, llama.cpp server).
 *
 * As StructuredCompletionInterface it sends the schema as response_format; for a
 * server without structured output wrap it instead: new PromptedJson($transport).
 */
final readonly class OpenAiCompatible implements StructuredCompletionInterface, TextCompletionInterface
{
    /**
     * @param string $baseUrl up to the version, e.g. https://api.openai.com/v1 or http://localhost:11434/v1
     * @param string|null $apiKey sent as a Bearer token; local servers usually need none
     * @param array<string, mixed> $options merged into the request body, e.g. ['temperature' => 0]
     */
    public function __construct(
        private HttpJsonClient $http,
        private string $baseUrl,
        private string $model,
        #[SensitiveParameter]
        private string|null $apiKey = null,
        private array $options = [],
    ) {
    }

    /**
     * The message of an error in an answer: {"message": …, "code": …} or a string.
     */
    private static function error(mixed $error): string
    {
        if (is_array($error)) {
            $message = is_string($error['message'] ?? null) ? $error['message'] : json_encode($error, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

            return (string) $message . (is_scalar($error['code'] ?? null) ? ' (' . $error['code'] . ')' : '');
        }

        return is_scalar($error) ? (string) $error : 'unknown';
    }

    public function completeText(Prompt $prompt): string
    {
        return $this->ask($prompt);
    }

    public function completeJson(Prompt $prompt, JsonSchema $schema): array
    {
        $content = $this->ask($prompt, [
            'type' => 'json_schema',
            'json_schema' => ['name' => $schema->name, 'schema' => $schema->schema, 'strict' => true],
        ]);

        try {
            $decoded = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidResponseException('The model answered with invalid JSON.', previous: $exception);
        }

        if (!is_array($decoded)) {
            throw new InvalidResponseException('The model answered with a JSON scalar.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed>|null $responseFormat
     */
    private function ask(Prompt $prompt, array|null $responseFormat = null): string
    {
        $messages = $prompt->system === ''
            ? [['role' => 'user', 'content' => $prompt->user]]
            : [['role' => 'system', 'content' => $prompt->system], ['role' => 'user', 'content' => $prompt->user]];
        $body = ['model' => $this->model, 'messages' => $messages] + $this->options;

        if ($responseFormat !== null) {
            $body['response_format'] = $responseFormat;
        }

        $answer = $this->http->post(
            rtrim($this->baseUrl, '/') . '/chat/completions',
            $body,
            $this->apiKey === null ? [] : ['Authorization' => 'Bearer ' . $this->apiKey],
        );
        $choice = is_array($answer['choices'] ?? null) && is_array($answer['choices'][0] ?? null) ? $answer['choices'][0] : [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $finish = is_string($choice['finish_reason'] ?? null) ? $choice['finish_reason'] : null;

        // a provider that failed after its headers: OpenRouter answers 200 with the error in the body, alone or
        // beside the part of the answer that was made
        foreach ([$answer['error'] ?? null, $choice['error'] ?? null] as $error) {
            if ($error !== null) {
                throw new TransportException('The provider failed: ' . self::error($error));
            }
        }

        if (is_string($message['refusal'] ?? null) && $message['refusal'] !== '') {
            throw new InvalidResponseException('The model refused: ' . $message['refusal']);
        }

        // before the content: a model that reasons can spend the whole limit on its reasoning and write nothing
        if ($finish === 'length') {
            throw new InvalidResponseException('The answer was cut off by the token limit; send smaller batches or raise max_tokens.');
        }

        if (!is_string($message['content'] ?? null) || $message['content'] === '') {
            // a model warming up answers with nothing; another model or a later try does
            throw new InvalidResponseException('The answer has no message content (finish reason: ' . ($finish ?? 'none') . ').');
        }

        return $message['content'];
    }
}
