<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Entity\PremiumProxy;
use App\Repository\PremiumProxyRepository;
use App\Service\SecretBox;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Picks one enabled premium proxy at random and decrypts its URL only on demand.
 *
 * Premium proxies are outside the free proxy health pool, so selection has no
 * ProxyState health/cooldown logic; rows are simply filtered by enabled=true.
 * The decrypted URL is returned to the caller and must not be stored on a
 * long-lived property or logged.
 */
final class PremiumProxySelector
{
    public function __construct(
        private readonly PremiumProxyRepository $repository,
        // Lazy so a disabled kill switch or status command works without PREMIUM_PROXY_KEY.
        #[Autowire(lazy: true)]
        private readonly SecretBox $secretBox,
        private readonly RandomSource $random,
        #[Autowire('%env(bool:PREMIUM_PROXY_ENABLED)%')]
        private readonly bool $enabled = false,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function select(): ?PremiumProxy
    {
        if (!$this->enabled) {
            return null;
        }

        $proxies = $this->repository->findEnabled();
        $count = count($proxies);
        if ($count === 0) {
            return null;
        }

        $index = min($count - 1, max(0, (int) floor($this->random->nextFloat() * $count)));

        return $proxies[$index];
    }

    /**
     * Builds the Guzzle "proxy" option for one request; decrypting happens here
     * so the plaintext URL only lives in a local variable for this call.
     */
    public function buildProxyOption(PremiumProxy $proxy): string
    {
        $encrypted = $proxy->getEncryptedUrl();
        if ($encrypted === null || $encrypted === '') {
            throw new \RuntimeException('Premium proxy has no encrypted URL configured.');
        }

        try {
            $url = trim($this->secretBox->decrypt($encrypted));
        } catch (\RuntimeException $exception) {
            // Do not chain the original exception message into logs/callers.
            throw new \RuntimeException('Unable to decrypt premium proxy credentials.', 0, $exception);
        }

        if ($url === '') {
            throw new \RuntimeException('Premium proxy has an empty URL.');
        }

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        return 'http://'.$url;
    }
}
