<?php

declare(strict_types=1);

namespace Tests\Fakes;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use const JSON_THROW_ON_ERROR;

/**
 * Answers with the queued responses (or throws the queued exceptions) and keeps the requests.
 */
final class FakeHttpClient implements ClientInterface
{
    /**
     * @var list<RequestInterface>
     */
    public array $requests = [];

    /**
     * @param list<ResponseInterface|Throwable> $responses
     */
    public function __construct(private array $responses)
    {
    }

    /**
     * @param array<mixed> $body
     * @param array<string, string> $headers
     */
    public static function json(array $body, int $status = 200, array $headers = []): Response
    {
        return new Response($status, $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $response = array_shift($this->responses) ?? new Response(500);

        if ($response instanceof Throwable) {
            throw $response;
        }

        return $response;
    }

    /**
     * @return array<mixed>
     */
    public function body(int $request = 0): array
    {
        /** @var array<mixed> */
        return json_decode((string) $this->requests[$request]->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
