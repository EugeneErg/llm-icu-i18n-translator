<?php

declare(strict_types=1);

namespace Tests\Http;

use EugeneErg\LlmIcuI18nTranslator\Http\RetryPolicy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class RetryPolicyTest extends TestCase
{
    #[Test]
    public function onlyTemporaryStatusesAreRetried(): void
    {
        $policy = new RetryPolicy(maxAttempts: 3);

        $this->assertTrue($policy->shouldRetry(429, 1));
        $this->assertTrue($policy->shouldRetry(529, 2));
        $this->assertFalse($policy->shouldRetry(529, 3));
        $this->assertFalse($policy->shouldRetry(400, 1));
        $this->assertFalse(RetryPolicy::none()->shouldRetry(429, 1));
    }

    #[Test]
    public function delaysDoubleAndAreCapped(): void
    {
        $policy = new RetryPolicy(firstDelaySeconds: 1.5, maxDelaySeconds: 5.0);

        $this->assertSame(1.5, $policy->delay(1));
        $this->assertSame(3.0, $policy->delay(2));
        $this->assertSame(5.0, $policy->delay(3));
    }

    #[Test]
    public function retryAfterWins(): void
    {
        $policy = new RetryPolicy(maxDelaySeconds: 20.0);

        $this->assertSame(4.0, $policy->delay(1, '4'));
        $this->assertSame(20.0, $policy->delay(1, '3600'));
        $this->assertSame(0.0, $policy->delay(1, '-1'));
        $this->assertSame(1.0, $policy->delay(1, 'Wed, 21 Oct 2026 07:28:00 GMT'), 'an HTTP date is not parsed: the own delay is used');
    }
}
