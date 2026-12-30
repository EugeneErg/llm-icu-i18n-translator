<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Http;

use EugeneErg\HttpProviderIcuI18nTranslator\Http\RetryPolicy as SharedRetryPolicy;

/**
 * When to ask again: rate limits (429), overload (503, 529) and gateway errors are
 * temporary, everything else is not. Waits double each time, a Retry-After header
 * of the server wins (capped by maxDelaySeconds).
 *
 * The rules are those of http-provider, shared with the other providers.
 */
final readonly class RetryPolicy
{
    /**
     * @param int<1, max> $maxAttempts
     * @param list<int> $statuses
     */
    public function __construct(
        public int $maxAttempts = 3,
        public float $firstDelaySeconds = 1.0,
        public float $maxDelaySeconds = 30.0,
        public array $statuses = [408, 429, 500, 502, 503, 504, 529],
    ) {
    }

    public static function none(): self
    {
        return new self(maxAttempts: 1);
    }

    public function shouldRetry(int $status, int $attempt): bool
    {
        return $this->shared()->shouldRetry($status, $attempt);
    }

    /**
     * @param int<1, max> $attempt the attempt that has just failed
     */
    public function delay(int $attempt, string $retryAfter = ''): float
    {
        return $this->shared()->delay($attempt, $retryAfter);
    }

    /**
     * @internal
     */
    public function shared(): SharedRetryPolicy
    {
        return new SharedRetryPolicy($this->maxAttempts, $this->firstDelaySeconds, $this->maxDelaySeconds, $this->statuses);
    }
}
