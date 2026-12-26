<?php

declare(strict_types=1);

namespace Tests;

use Anibalealvarezs\KlaviyoApi\Support\KlaviyoErrorClassifier;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class KlaviyoErrorHandlingTest extends TestCase
{
    private function makeException(int $status, array $headers = [], ?array $body = null): RequestException
    {
        $payload = $body ?? ['errors' => [['status' => $status, 'detail' => 'Error ' . $status]]];

        return new RequestException(
            'HTTP ' . $status,
            new Request('GET', 'https://a.klaviyo.com/api/accounts'),
            new Response($status, $headers, json_encode($payload))
        );
    }

    public function testClassifiesAuthErrors(): void
    {
        foreach ([401, 403] as $status) {
            $result = KlaviyoErrorClassifier::classify($this->makeException($status));
            $this->assertSame('fatal_auth', $result['category']);
            $this->assertFalse($result['should_retry']);
            $this->assertFalse(KlaviyoErrorClassifier::isRetryable($this->makeException($status)));
        }
    }

    public function testClassifiesNotFoundAndInvalidRequest(): void
    {
        $notFound = KlaviyoErrorClassifier::classify($this->makeException(404));
        $this->assertSame('not_found', $notFound['category']);
        $this->assertFalse($notFound['should_retry']);

        foreach ([400, 422] as $status) {
            $invalid = KlaviyoErrorClassifier::classify($this->makeException($status));
            $this->assertSame('fatal_request', $invalid['category']);
            $this->assertFalse($invalid['should_retry']);
        }
    }

    public function testClassifiesShortRateLimitAsRetryableWithRetryAfterDelay(): void
    {
        $ex = $this->makeException(429, ['Retry-After' => '5'], [
            'errors' => [['status' => 429, 'code' => 'throttled', 'detail' => 'Request was throttled.']],
        ]);

        $result = KlaviyoErrorClassifier::classify($ex);
        $this->assertSame('retryable', $result['category']);
        $this->assertTrue($result['should_retry']);
        $this->assertSame(5000, $result['delay_ms']);
        $this->assertTrue(KlaviyoErrorClassifier::isRetryable($ex));
    }

    public function testClassifiesLongRetryAfterOrDailyRateLimitAsQuota(): void
    {
        $longDelay = $this->makeException(429, ['Retry-After' => '3600'], [
            'errors' => [['status' => 429, 'code' => 'throttled', 'detail' => 'Request was throttled.']],
        ]);
        $resultLong = KlaviyoErrorClassifier::classify($longDelay);
        $this->assertSame('quota', $resultLong['category']);
        $this->assertFalse($resultLong['should_retry']);
        $this->assertFalse(KlaviyoErrorClassifier::isRetryable($longDelay));

        $daily = $this->makeException(429, ['Retry-After' => '60'], [
            'errors' => [['status' => 429, 'detail' => 'Daily limit exceeded for reporting endpoint.']],
        ]);
        $resultDaily = KlaviyoErrorClassifier::classify($daily);
        $this->assertSame('quota', $resultDaily['category']);
        $this->assertFalse($resultDaily['should_retry']);
    }

    public function testClassifiesServerErrorsAsRetryable(): void
    {
        $result = KlaviyoErrorClassifier::classify($this->makeException(500));
        $this->assertSame('retryable', $result['category']);
        $this->assertTrue($result['should_retry']);
    }
}
