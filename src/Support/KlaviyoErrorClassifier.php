<?php

declare(strict_types=1);

namespace Anibalealvarezs\KlaviyoApi\Support;

use Exception;
use GuzzleHttp\Exception\RequestException;

final class KlaviyoErrorClassifier
{
    public const MAX_RETRYABLE_DELAY_SECONDS = 300;

    /**
     * @param mixed $input
     * @return array<string, mixed>
     */
    public static function normalize(mixed $input): array
    {
        $payload = self::extractPayload($input);
        $errors = is_array($payload['errors'] ?? null) ? $payload['errors'] : [];
        $firstError = is_array($errors[0] ?? null) ? $errors[0] : [];

        return [
            'message' => self::normalizeString($firstError['detail'] ?? null)
                ?? self::normalizeString($firstError['title'] ?? null)
                ?? self::extractMessageFallback($input),
            'status' => self::normalizeInt($firstError['status'] ?? null) ?? self::extractStatusCode($input),
            'code' => self::normalizeString($firstError['code'] ?? null),
            'retry_after' => self::extractRetryAfterSeconds($input),
            'raw' => $firstError,
        ];
    }

    /**
     * @param mixed $input
     * @return array{category: string, reason: string, should_retry: bool, delay_ms: int}
     */
    public static function classify(mixed $input): array
    {
        $normalized = self::normalize($input);
        $message = strtolower((string) ($normalized['message'] ?? ''));
        $status = $normalized['status'];
        $code = strtolower((string) ($normalized['code'] ?? ''));
        $retryAfterSeconds = $normalized['retry_after'];

        if (in_array($status, [401, 403], true)) {
            return [
                'category' => 'fatal_auth',
                'reason' => $status === 401 ? 'klaviyo_unauthorized' : 'klaviyo_forbidden',
                'should_retry' => false,
                'delay_ms' => 0,
            ];
        }

        if ($status === 404) {
            return [
                'category' => 'not_found',
                'reason' => 'klaviyo_not_found',
                'should_retry' => false,
                'delay_ms' => 0,
            ];
        }

        if (in_array($status, [400, 422], true)) {
            return [
                'category' => 'fatal_request',
                'reason' => 'klaviyo_invalid_request',
                'should_retry' => false,
                'delay_ms' => 0,
            ];
        }

        $isDailyQuota = str_contains($message, 'daily')
            || str_contains($code, 'daily')
            || ($retryAfterSeconds !== null && $retryAfterSeconds > self::MAX_RETRYABLE_DELAY_SECONDS);

        $isRateLimitSignal = $status === 429
            || str_contains($code, 'rate_limit')
            || str_contains($code, 'throttl')
            || str_contains($message, 'rate limit')
            || str_contains($message, 'too many requests')
            || str_contains($message, 'throttl');

        if ($isRateLimitSignal) {
            if ($isDailyQuota) {
                return [
                    'category' => 'quota',
                    'reason' => 'klaviyo_daily_quota_exceeded',
                    'should_retry' => false,
                    'delay_ms' => 0,
                ];
            }

            return [
                'category' => 'retryable',
                'reason' => 'klaviyo_rate_limit',
                'should_retry' => true,
                'delay_ms' => $retryAfterSeconds !== null && $retryAfterSeconds > 0
                    ? $retryAfterSeconds * 1000
                    : 1000,
            ];
        }

        if ($status !== null && $status >= 500 && $status < 600) {
            return [
                'category' => 'retryable',
                'reason' => 'klaviyo_server_error',
                'should_retry' => true,
                'delay_ms' => 1000,
            ];
        }

        return [
            'category' => 'unknown',
            'reason' => 'klaviyo_unknown',
            'should_retry' => false,
            'delay_ms' => 0,
        ];
    }

    public static function isRetryable(mixed $input): bool
    {
        return self::classify($input)['should_retry'] === true;
    }

    /**
     * @param mixed $input
     * @return array<string, mixed>
     */
    private static function extractPayload(mixed $input): array
    {
        if (is_array($input)) {
            return $input;
        }

        if ($input instanceof RequestException && $input->hasResponse()) {
            $body = $input->getResponse()->getBody();
            $body->rewind();
            $contents = json_decode($body->getContents(), true);
            $body->rewind();

            return is_array($contents) ? $contents : [];
        }

        if ($input instanceof Exception) {
            $prev = $input->getPrevious();
            if ($prev instanceof RequestException && $prev->hasResponse()) {
                return self::extractPayload($prev);
            }

            $fromMessage = json_decode($input->getMessage(), true);
            return is_array($fromMessage) ? $fromMessage : [];
        }

        if (is_string($input)) {
            $contents = json_decode($input, true);
            return is_array($contents) ? $contents : [];
        }

        return [];
    }

    private static function extractRetryAfterSeconds(mixed $input): ?int
    {
        $requestException = null;
        if ($input instanceof RequestException && $input->hasResponse()) {
            $requestException = $input;
        } elseif ($input instanceof Exception && $input->getPrevious() instanceof RequestException && $input->getPrevious()->hasResponse()) {
            $requestException = $input->getPrevious();
        }

        if ($requestException !== null) {
            $header = trim($requestException->getResponse()->getHeaderLine('Retry-After'));
            if ($header !== '' && is_numeric($header)) {
                return (int) $header;
            }
        }

        if (is_array($input) && isset($input['retry_after']) && is_numeric($input['retry_after'])) {
            return (int) $input['retry_after'];
        }

        return null;
    }

    private static function extractMessageFallback(mixed $input): ?string
    {
        if ($input instanceof Exception) {
            return $input->getMessage();
        }

        return self::normalizeString($input);
    }

    private static function extractStatusCode(mixed $input): ?int
    {
        if ($input instanceof RequestException && $input->hasResponse()) {
            return $input->getResponse()->getStatusCode();
        }

        if ($input instanceof Exception && is_numeric($input->getCode()) && $input->getCode() > 0) {
            return (int) $input->getCode();
        }

        if (is_array($input) && isset($input['status']) && is_numeric($input['status'])) {
            return (int) $input['status'];
        }

        return null;
    }

    private static function normalizeString(mixed $value): ?string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return null;
        }

        $normalized = trim((string) $value);
        return $normalized === '' ? null : $normalized;
    }

    private static function normalizeInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }
}
