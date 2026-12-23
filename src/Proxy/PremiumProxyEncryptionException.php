<?php

declare(strict_types=1);

namespace App\Proxy;

/**
 * Thrown when the premium proxy URL cannot be encrypted because the
 * PREMIUM_PROXY_KEY environment value is missing or invalid.
 */
final class PremiumProxyEncryptionException extends \RuntimeException
{
}
