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
    public const DEFAULT_SCHEME = 'http';
    public const ALLOWED_SCHEMES = ['http', 'https', 'socks5', 'socks5h'];

    /**
     * Overall shape after normalizeUrl(): scheme://username:password@host:port.
     * Usernames may not contain ':', '@', '/' or whitespace. Passwords may
     * contain ':' after the first colon because only the first colon separates
     * username from password (RFC 3986 userinfo allows it), but not '@', '/'
     * or whitespace.
     */
    public const URL_PATTERN = '~^(https?|socks5h?)://([^:@/\s]+):([^@/\s]+)@([A-Za-z0-9.\-]+):([0-9]{1,5})$~D';
    public const LABEL_MAX_LENGTH = 100;

    public function __construct(
        private readonly PremiumProxyRepository $proxies,
        #[Autowire(lazy: true)]
        private readonly SecretBox $secretBox,
    ) {
    }

    /**
     * Adds the default scheme when the caller omits one and lowercases an
     * explicit scheme. Whitespace is validated, not silently trimmed.
     */
    public static function normalizeUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }

        if (preg_match('~^([A-Za-z][A-Za-z0-9+.-]*)://~', $url, $matches) === 1) {
            return strtolower($matches[1]).'://'.substr($url, strlen($matches[0]));
        }

        return self::DEFAULT_SCHEME.'://'.$url;
    }

    public static function isValidUrl(string $url): bool
    {
        return self::hostPortFromUrl($url) !== null;
    }

    public static function hostPortFromUrl(string $url): ?string
    {
        try {
            return self::parseUrl($url)['hostPort'];
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Validates and normalizes a proxy URL. Error messages are intentionally
     * specific but never include the submitted URL or credentials.
     *
     * @return array{url: string, username: string, password: string, host: string, port: int, hostPort: string}
     */
    public static function parseUrl(string $url): array
    {
        if ($url === '') {
            throw new \InvalidArgumentException('Proxy URL is required.');
        }

        if (preg_match('~\s~', $url) === 1) {
            throw new \InvalidArgumentException('Proxy URL must not contain whitespace.');
        }

        $normalized = self::normalizeUrl($url);
        $schemeEnd = strpos($normalized, '://');
        $scheme = $schemeEnd === false ? '' : substr($normalized, 0, $schemeEnd);
        if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            throw new \InvalidArgumentException('Scheme must be http, https, socks5 or socks5h, or omit it for http.');
        }

        $rest = substr($normalized, $schemeEnd + 3);
        if ($rest === '') {
            throw new \InvalidArgumentException("Missing '@' and host:port: expected user:password@host:port.");
        }

        // Use the last '@' so an '@' in the password is reported as invalid
        // credentials instead of as an invalid host.
        $atPos = strrpos($rest, '@');
        if ($atPos === false) {
            throw new \InvalidArgumentException("Missing '@': expected user:password@host:port.");
        }

        $userInfo = substr($rest, 0, $atPos);
        $hostPart = substr($rest, $atPos + 1);
        if ($hostPart === '') {
            throw new \InvalidArgumentException('Missing host:port after the @.');
        }

        if (strpbrk($hostPart, '/?#') !== false) {
            throw new \InvalidArgumentException('Proxy URL must end with host:port and must not include a path or query.');
        }

        if ($userInfo === '') {
            throw new \InvalidArgumentException('Username or password is empty.');
        }

        $colonPos = strpos($userInfo, ':');
        if ($colonPos === false) {
            throw new \InvalidArgumentException('Username or password is empty: expected user:password@host:port.');
        }

        $username = substr($userInfo, 0, $colonPos);
        $password = substr($userInfo, $colonPos + 1);
        if ($username === '' || $password === '') {
            throw new \InvalidArgumentException('Username or password is empty.');
        }

        if (preg_match('~[:@/\s\x00-\x1F\x7F]~', $username) === 1) {
            throw new \InvalidArgumentException("Username must not contain ':', '@', '/' or whitespace.");
        }

        // ':' is allowed in passwords because only the first colon splits
        // username from password, so later colons are unambiguous.
        if (preg_match('~[@/\s\x00-\x1F\x7F]~', $password) === 1) {
            throw new \InvalidArgumentException("Password must not contain '@', '/' or whitespace (':' is allowed after the first colon).");
        }

        $portColonPos = strrpos($hostPart, ':');
        if ($portColonPos === false) {
            throw new \InvalidArgumentException('Missing host:port after the @.');
        }

        $host = substr($hostPart, 0, $portColonPos);
        $portString = substr($hostPart, $portColonPos + 1);
        if ($host === '' || $portString === '') {
            throw new \InvalidArgumentException('Missing host:port after the @.');
        }

        if (preg_match('~^[A-Za-z0-9.\-]+$~D', $host) !== 1) {
            throw new \InvalidArgumentException('Host must contain only letters, digits, dots and hyphens.');
        }

        if (preg_match('~^[0-9]{1,5}$~D', $portString) !== 1) {
            throw new \InvalidArgumentException('Port must be between 1 and 65535.');
        }

        $port = (int) $portString;
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('Port must be between 1 and 65535.');
        }

        return [
            'url' => $normalized,
            'username' => $username,
            'password' => $password,
            'host' => $host,
            'port' => $port,
            'hostPort' => $host.':'.$port,
        ];
    }

    public function add(string $url, ?string $label = null, bool $enabled = true, ?string $hostPort = null): PremiumProxy
    {
        $parsed = self::parseUrl($url);

        if ($label !== null && mb_strlen($label) > self::LABEL_MAX_LENGTH) {
            throw new \InvalidArgumentException('Label must be at most 100 characters.');
        }

        $hostPort = $hostPort !== null && trim($hostPort) !== '' ? trim($hostPort) : $parsed['hostPort'];

        try {
            $encryptedUrl = $this->secretBox->encrypt($parsed['url']);
        } catch (\RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'PREMIUM_PROXY_KEY is not set')) {
                throw new PremiumProxyEncryptionException('Could not store the proxy: encryption key PREMIUM_PROXY_KEY is not configured.');
            }

            throw new PremiumProxyEncryptionException('Could not store the proxy: encryption key PREMIUM_PROXY_KEY is invalid.');
        }

        $proxy = $this->proxies->findOneBy(['hostPort' => $hostPort]) ?? new PremiumProxy();
        $proxy
            ->setHostPort($hostPort)
            ->setLabel($label ?? $proxy->getLabel())
            ->setEncryptedUrl($encryptedUrl)
            ->setEnabled($enabled);
        $this->proxies->save($proxy, true);

        return $proxy;
    }
}
