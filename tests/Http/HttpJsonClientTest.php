<?php

declare(strict_types=1);

namespace Tests\Http;

use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Http\HttpJsonClient;
use EugeneErg\LlmIcuI18nTranslator\Http\RetryPolicy;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;
use Tests\Fakes\FakeHttpClient;

/**
 * @internal
 */
final class HttpJsonClientTest extends TestCase
{
    /**
     * @var list<float>
     */
    private array $sleeps = [];

    #[Test]
    public function postsJsonWithTheHeaders(): void
    {
        $http = new FakeHttpClient([FakeHttpClient::json(['ok' => true])]);

        $result = $this->client($http)->post('https://api.test/x', ['text' => 'Привет/hi'], ['Authorization' => 'Bearer k']);

        $this->assertSame(['ok' => true], $result);
        $request = $http->requests[0];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api.test/x', (string) $request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('Bearer k', $request->getHeaderLine('Authorization'));
        $this->assertSame('{"text":"Привет/hi"}', (string) $request->getBody());
    }

    #[Test]
    public function temporaryErrorsAreRetriedWithTheServerDelay(): void
    {
        $http = new FakeHttpClient([
            new Response(429, ['Retry-After' => '7']),
            new Response(529),
            FakeHttpClient::json(['ok' => true]),
        ]);

        $this->assertSame(['ok' => true], $this->client($http)->post('https://api.test', []));
        $this->assertSame([7.0, 2.0], $this->sleeps);
    }

    #[Test]
    public function permanentErrorsAreNotRetried(): void
    {
        $http = new FakeHttpClient([new Response(401, [], '{"error":"invalid key"}')]);

        try {
            $this->client($http)->post('https://api.test', []);
            self::fail('expected an exception');
        } catch (TransportException $exception) {
            $this->assertSame(401, $exception->getCode());
            $this->assertSame('HTTP 401: {"error":"invalid key"}', $exception->getMessage());
            $this->assertCount(1, $http->requests);
        }
    }

    /**
     * The message alone would be "Provider returned error".
     */
    #[Test]
    public function theReasonBesideTheMessageIsKept(): void
    {
        $answer = '{"error":{"message":"Provider returned error","code":400,"metadata":{"raw":"the model is gone"}}}';

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('HTTP 400: ' . $answer);

        $this->client(new FakeHttpClient([new Response(400, [], $answer)]))->post('https://api.test', []);
    }

    #[Test]
    public function retriesEnd(): void
    {
        $http = new FakeHttpClient([new Response(503), new Response(503), new Response(503)]);

        try {
            $this->client($http)->post('https://api.test', []);
            self::fail('expected an exception');
        } catch (TransportException) {
            $this->assertCount(3, $http->requests);
        }
    }

    #[Test]
    public function networkErrorsBecomeTransportErrors(): void
    {
        $failure = new class('connection refused') extends RuntimeException implements ClientExceptionInterface {};

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('HTTP request failed: connection refused');

        $this->client(new FakeHttpClient([$failure]))->post('https://api.test', []);
    }

    #[Test]
    public function invalidJsonIsAnInvalidResponse(): void
    {
        $this->expectException(InvalidResponseException::class);

        $this->client(new FakeHttpClient([new Response(200, [], '<html>')]))->post('https://api.test', []);
    }

    #[Test]
    public function scalarJsonIsAnInvalidResponse(): void
    {
        $this->expectException(InvalidResponseException::class);

        $this->client(new FakeHttpClient([new Response(200, [], '"text"')]))->post('https://api.test', []);
    }

    #[Test]
    public function theDefaultSleepWaits(): void
    {
        $factory = new Psr17Factory();
        $client = new HttpJsonClient(
            new FakeHttpClient([new Response(503), FakeHttpClient::json([])]),
            $factory,
            $factory,
            new RetryPolicy(firstDelaySeconds: 0.01),
        );
        $start = microtime(true);

        $client->post('https://api.test', []);

        $this->assertGreaterThanOrEqual(0.009, microtime(true) - $start);
    }

    private function client(FakeHttpClient $http): HttpJsonClient
    {
        $factory = new Psr17Factory();

        return new HttpJsonClient($http, $factory, $factory, new RetryPolicy(firstDelaySeconds: 1.0), function (float $seconds): void {
            $this->sleeps[] = $seconds;
        });
    }
}
