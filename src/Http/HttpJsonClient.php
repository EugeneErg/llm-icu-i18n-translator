<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Http;

use Closure;
use EugeneErg\HttpProviderIcuI18nTranslator\Exceptions\InvalidResponseException as SharedInvalidResponseException;
use EugeneErg\HttpProviderIcuI18nTranslator\Exceptions\TransportException as SharedTransportException;
use EugeneErg\HttpProviderIcuI18nTranslator\Http\HttpJsonClient as SharedHttpJsonClient;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * POSTs JSON and decodes the JSON answer, asking again on temporary errors.
 * Shared by every HTTP transport; headers (and so API keys) never get into exceptions.
 *
 * The client is that of http-provider; here its errors become those of a model, which a transport
 * without HTTP (a command) throws as well.
 */
final readonly class HttpJsonClient
{
    private SharedHttpJsonClient $http;

    /**
     * @param (Closure(float): void)|null $sleep waits the given seconds; replaced in tests
     */
    public function __construct(
        ClientInterface $client,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        RetryPolicy $retryPolicy = new RetryPolicy(),
        Closure|null $sleep = null,
    ) {
        $this->http = new SharedHttpJsonClient($client, $requestFactory, $streamFactory, $retryPolicy->shared(), $sleep, 'The server');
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
        try {
            return $this->http->post($url, $body, $headers);
        } catch (SharedInvalidResponseException $exception) {
            throw new InvalidResponseException($exception->getMessage(), previous: $exception);
        } catch (SharedTransportException $exception) {
            $status = $exception->getCode();

            // the answer as it came: OpenRouter says "Provider returned error" and keeps the reason in the metadata
            throw new TransportException(
                $status === 0
                    ? 'HTTP request failed: ' . $exception->getPrevious()?->getMessage()
                    : "HTTP {$status}: {$exception->answer}",
                $status,
                $exception,
            );
        }
    }
}
