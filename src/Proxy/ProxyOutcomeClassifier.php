<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;

/**
 * Classifies a single fetch attempt using only its transport/HTTP result.
 *
 * Rule for ambiguous gateway statuses: 407 and bodyless 502/503 mean the proxy
 * itself failed (network_error), while 502/503 carrying a body and any other
 * 5xx are treated as target_error. A plain 404 is also target_error. Any
 * exception/error without a recognized network signature and without a status
 * is assumed to be a transport failure because no target response was received.
 */
final class ProxyOutcomeClassifier
{
    private const BLOCK_MARKERS = [
        'IP address is blocked',
        'IP-Adresse wurde blockiert',
    ];

    private const CAPTCHA_MARKER = 'captcha';

    private const NETWORK_ERROR_PATTERNS = [
        '/ConnectException/i',
        '/ProxyConnect/i',
        '/failed to connect/i',
        '/could not (?:connect|resolve)/i',
        '/connection (?:refused|reset|timed out)/i',
        '/timed out/i',
        '/timeout/i',
        '/\bSSL\b/i',
        '/\bTLS\b/i',
        '/cURL error (?:6|7|28|35|52|56)/i',
    ];

    public function classify(?int $status, ?string $error, ?string $body, ProxyTarget $target): ProxyOutcome
    {
        if ($this->containsBlockMarker($body) || $this->containsBlockMarker($error)) {
            return ProxyOutcome::BLOCKED;
        }

        if ($status === 407) {
            return ProxyOutcome::NETWORK_ERROR;
        }

        if (($status === 502 || $status === 503) && ($body === null || trim($body) === '')) {
            return ProxyOutcome::NETWORK_ERROR;
        }

        if ($error !== null && $this->isNetworkError($error)) {
            return ProxyOutcome::NETWORK_ERROR;
        }

        if ($status !== null) {
            if ($status === 403 || $status === 429) {
                return ProxyOutcome::BLOCKED;
            }

            if ($status >= 200 && $status < 300) {
                if ($this->containsCaptcha($body)) {
                    return ProxyOutcome::BLOCKED;
                }

                return ProxyOutcome::SUCCESS;
            }

            return ProxyOutcome::TARGET_ERROR;
        }

        return ProxyOutcome::NETWORK_ERROR;
    }

    private function containsBlockMarker(?string $text): bool
    {
        if ($text === null) {
            return false;
        }

        foreach (self::BLOCK_MARKERS as $marker) {
            if (stripos($text, $marker) !== false) {
                return true;
            }
        }

        return false;
    }

    private function containsCaptcha(?string $body): bool
    {
        return $body !== null && stripos($body, self::CAPTCHA_MARKER) !== false;
    }

    private function isNetworkError(string $error): bool
    {
        foreach (self::NETWORK_ERROR_PATTERNS as $pattern) {
            if (preg_match($pattern, $error) === 1) {
                return true;
            }
        }

        return false;
    }
}
