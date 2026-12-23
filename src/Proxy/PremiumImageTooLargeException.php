<?php

declare(strict_types=1);

namespace App\Proxy;

/**
 * Thrown from an on_headers callback when a premium image's Content-Length
 * exceeds the remaining image share, aborting the download before the body.
 */
final class PremiumImageTooLargeException extends \RuntimeException
{
    public function __construct(
        public readonly int $contentLength,
        public readonly int $remainingBytes,
    ) {
        parent::__construct(sprintf(
            'Image size %d bytes exceeds remaining premium image share of %d bytes.',
            $contentLength,
            $remainingBytes,
        ));
    }
}
