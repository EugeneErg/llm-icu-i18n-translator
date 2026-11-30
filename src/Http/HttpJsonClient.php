<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Http;

use Closure;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

use function is_array;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * POSTs JSON and decodes the JSON answer, asking again on temporary errors.
 * Shared by every HTTP transport; headers (and so API keys) never get into exceptions.
 */
final readonly class HttpJsonClient
{
    /**
     * @var Closure(float): void
     */
    private Closure $sleep;

    /**
     * @param (Closure(float): void)|null $sleep waits the given seconds; replaced in tests
     */
    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private RetryPolicy $retryPolicy = new RetryPolicy(),
        Closure|null $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
    }

    /**
     * @return array<mixed>
     *
     * @throws InvalidResponseException
     */
    private static function decode(string $content): array
    {
        try {
            $decoded = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidResponseException('The server answered with invalid JSON.', previous: $exception);
        }

        if (!is_array($decoded)) {
            throw new InvalidResponseException('The server answered with a JSON scalar.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     *
     * @return array<mixed>
     *
     * @throws InvalidResponseException
     * @throws TransportException
     */
    public function post(string $url, array $body, array $headers = []): array
    {
        $request = $this->requestFactory->createRequest('POST', $url)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withBody($this->streamFactory->createStream(
                json_encode($body, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),
            ));

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        for ($attempt = 1;; ++$attempt) {
            try {
                $response = $this->client->sendRequest($request);
            } catch (ClientExceptionInterface $exception) {
                throw new TransportException('HTTP request failed: ' . $exception->getMessage(), previous: $exception);
            }

            $status = $response->getStatusCode();
            $content = (string) $response->getBody();

            if ($status < 400) {
                return self::decode($content);
            }

            if (!$this->retryPolicy->shouldRetry($status, $attempt)) {
                throw new TransportException("HTTP {$status}: " . mb_substr($content, 0, 500), $status);
            }

            ($this->sleep)($this->retryPolicy->delay($attempt, $response->getHeaderLine('Retry-After')));
        }
    }
}
