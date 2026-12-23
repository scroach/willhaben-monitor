<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Entity\PremiumProxy;
use App\Repository\PremiumProxyRepository;
use App\Service\SecretBox;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shared premium proxy registration path used by the CLI command and dashboard.
 */
final class PremiumProxyRegistrar
{
    public const URL_PATTERN = '~^(https?|socks5h?)://([^:@/\s]+):([^@/\s]+)@([A-Za-z0-9.\-]+):([0-9]{1,5})$~D';
    public const LABEL_MAX_LENGTH = 100;

    public function __construct(
        private readonly PremiumProxyRepository $proxies,
        #[Autowire(lazy: true)]
        private readonly SecretBox $secretBox,
    ) {
    }

    public static function isValidUrl(string $url): bool
    {
        return self::hostPortFromUrl($url) !== null;
    }

    public static function hostPortFromUrl(string $url): ?string
    {
        if (preg_match(self::URL_PATTERN, $url, $matches) !== 1) {
            return null;
        }

        $port = (int) $matches[5];
        if ($port < 1 || $port > 65535) {
            return null;
        }

        return $matches[4].':'.$port;
    }

    public function add(string $url, ?string $label = null, bool $enabled = true, ?string $hostPort = null): PremiumProxy
    {
        $parsedHostPort = self::hostPortFromUrl($url);
        if ($parsedHostPort === null) {
            throw new \InvalidArgumentException('Invalid premium proxy URL.');
        }

        if ($label !== null && mb_strlen($label) > self::LABEL_MAX_LENGTH) {
            throw new \InvalidArgumentException('Premium proxy label is too long.');
        }

        $hostPort = $hostPort !== null && trim($hostPort) !== '' ? trim($hostPort) : $parsedHostPort;

        $proxy = $this->proxies->findOneBy(['hostPort' => $hostPort]) ?? new PremiumProxy();
        $proxy
            ->setHostPort($hostPort)
            ->setLabel($label ?? $proxy->getLabel())
            ->setEncryptedUrl($this->secretBox->encrypt($url))
            ->setEnabled($enabled);
        $this->proxies->save($proxy, true);

        return $proxy;
    }
}
