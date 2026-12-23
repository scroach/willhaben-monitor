<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Entity\PremiumProxy;
use App\Proxy\PremiumProxyEncryptionException;
use App\Proxy\PremiumProxyRegistrar;
use App\Repository\PremiumProxyRepository;
use App\Service\SecretBox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PremiumProxyRegistrarTest extends TestCase
{
    #[DataProvider('normalizedUrls')]
    public function testNormalizeUrl(string $url, string $expected): void
    {
        $this->assertSame($expected, PremiumProxyRegistrar::normalizeUrl($url));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalizedUrls(): iterable
    {
        yield 'scheme-less adds http' => ['user:pass@proxy.example.com:8080', 'http://user:pass@proxy.example.com:8080'];
        yield 'keeps explicit http' => ['http://user:pass@proxy.example.com:8080', 'http://user:pass@proxy.example.com:8080'];
        yield 'keeps explicit https' => ['https://user:pass@proxy.example.com:8443', 'https://user:pass@proxy.example.com:8443'];
        yield 'keeps explicit socks5' => ['socks5://user:pass@proxy.example.com:1080', 'socks5://user:pass@proxy.example.com:1080'];
        yield 'keeps explicit socks5h' => ['socks5h://user:pass@proxy.example.com:1080', 'socks5h://user:pass@proxy.example.com:1080'];
        yield 'lowercases scheme' => ['SOCKS5://user:pass@proxy.example.com:1080', 'socks5://user:pass@proxy.example.com:1080'];
        yield 'empty stays empty' => ['', ''];
    }

    #[DataProvider('validUrls')]
    public function testValidUrlSamples(string $url, string $expectedHostPort): void
    {
        $this->assertTrue(PremiumProxyRegistrar::isValidUrl($url));
        $this->assertSame($expectedHostPort, PremiumProxyRegistrar::hostPortFromUrl($url));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validUrls(): iterable
    {
        yield 'http ip' => ['http://user:pass@1.2.3.4:8080', '1.2.3.4:8080'];
        yield 'https host' => ['https://user:pass@proxy.example.com:3128', 'proxy.example.com:3128'];
        yield 'socks5' => ['socks5://u:p@host-1.example.com:1080', 'host-1.example.com:1080'];
        yield 'socks5h max port' => ['socks5h://user:pa_ss-1@sub.domain.example:65535', 'sub.domain.example:65535'];
        yield 'min port' => ['http://a:b@host.example:1', 'host.example:1'];
        yield 'scheme-less defaults to http' => ['user:pass@proxy.example.com:8080', 'proxy.example.com:8080'];
        yield 'special username and password chars' => [
            'socks5h://user_name-1.test%+~!$&*:pa:ss_word-1.test%+~!$&*@sub.domain.example:1080',
            'sub.domain.example:1080',
        ];
        yield 'colon in password after first colon' => ['http://user:pa:ss:word@proxy.example.com:8080', 'proxy.example.com:8080'];
    }

    #[DataProvider('invalidUrlsWithMessages')]
    public function testInvalidUrlSamplesThrowSpecificMessage(string $url, string $expectedMessage): void
    {
        $this->assertFalse(PremiumProxyRegistrar::isValidUrl($url));
        $this->assertNull(PremiumProxyRegistrar::hostPortFromUrl($url));

        try {
            PremiumProxyRegistrar::parseUrl($url);
            $this->fail('Expected invalid URL to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame($expectedMessage, $exception->getMessage());
            if ($url !== '') {
                $this->assertStringNotContainsString($url, $exception->getMessage());
            }
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidUrlsWithMessages(): iterable
    {
        yield 'empty' => ['', 'Proxy URL is required.'];
        yield 'whitespace' => ['http://user:secret@proxy.example.com:8080 ', 'Proxy URL must not contain whitespace.'];
        yield 'trailing newline' => ["http://user:secret@proxy.example.com:8080\n", 'Proxy URL must not contain whitespace.'];
        yield 'bad scheme' => ['ftp://user:secret@proxy.example.com:21', 'Scheme must be http, https, socks5 or socks5h, or omit it for http.'];
        yield 'empty authority' => ['http://', "Missing '@' and host:port: expected user:password@host:port."];
        yield 'missing at' => ['http://proxy.example.com:8080', "Missing '@': expected user:password@host:port."];
        yield 'empty credentials' => ['http://@proxy.example.com:8080', 'Username or password is empty.'];
        yield 'only username' => ['http://user@proxy.example.com:8080', 'Username or password is empty: expected user:password@host:port.'];
        yield 'empty username' => ['http://:secret@proxy.example.com:8080', 'Username or password is empty.'];
        yield 'empty password' => ['http://user:@proxy.example.com:8080', 'Username or password is empty.'];
        yield 'at in username' => ['http://us@er:secret@proxy.example.com:8080', "Username must not contain ':', '@', '/' or whitespace."];
        yield 'slash in username' => ['http://us/er:secret@proxy.example.com:8080', "Username must not contain ':', '@', '/' or whitespace."];
        yield 'at in password' => ['http://user:pa@ss@proxy.example.com:8080', "Password must not contain '@', '/' or whitespace (':' is allowed after the first colon)."];
        yield 'slash in password' => ['http://user:pa/ss@proxy.example.com:8080', "Password must not contain '@', '/' or whitespace (':' is allowed after the first colon)."];
        yield 'missing host:port after at' => ['http://user:secret@', 'Missing host:port after the @.'];
        yield 'missing port' => ['http://user:secret@proxy.example.com', 'Missing host:port after the @.'];
        yield 'empty host' => ['http://user:secret@:8080', 'Missing host:port after the @.'];
        yield 'empty port' => ['http://user:secret@proxy.example.com:', 'Missing host:port after the @.'];
        yield 'trailing path' => ['http://user:secret@proxy.example.com:8080/path', 'Proxy URL must end with host:port and must not include a path or query.'];
        yield 'query string' => ['http://user:secret@proxy.example.com:8080?x=1', 'Proxy URL must end with host:port and must not include a path or query.'];
        yield 'slash in host' => ['http://user:secret@proxy/example.com:8080', 'Proxy URL must end with host:port and must not include a path or query.'];
        yield 'invalid host char' => ['http://user:secret@proxy_example.com:8080', 'Host must contain only letters, digits, dots and hyphens.'];
        yield 'non-numeric port' => ['http://user:secret@proxy.example.com:abc', 'Port must be between 1 and 65535.'];
        yield 'port zero' => ['http://user:secret@proxy.example.com:0', 'Port must be between 1 and 65535.'];
        yield 'port too large' => ['http://user:secret@proxy.example.com:65536', 'Port must be between 1 and 65535.'];
        yield 'port too many digits' => ['http://user:secret@proxy.example.com:100000', 'Port must be between 1 and 65535.'];
    }

    public function testAddEncryptsUrlAndSavesHostPort(): void
    {
        $saved = new \ArrayObject();
        $repository = $this->createStub(PremiumProxyRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $repository->method('save')->willReturnCallback(
            static function (PremiumProxy $proxy, bool $flush = false) use ($saved): void {
                $saved->append($proxy);
            },
        );
        $secretBox = new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $registrar = new PremiumProxyRegistrar($repository, $secretBox);

        $url = 'http://user:secret-pass@proxy.example.com:8080';
        $proxy = $registrar->add($url, 'primary');

        $this->assertCount(1, $saved);
        $this->assertSame('proxy.example.com:8080', $proxy->getHostPort());
        $this->assertSame('primary', $proxy->getLabel());
        $this->assertTrue($proxy->isEnabled());
        $this->assertNotSame($url, $proxy->getEncryptedUrl());
        $this->assertStringNotContainsString('secret-pass', (string) $proxy->getEncryptedUrl());
        $this->assertSame($url, $secretBox->decrypt((string) $proxy->getEncryptedUrl()));
    }

    public function testAddNormalizesSchemeLessUrlBeforeStoring(): void
    {
        $saved = new \ArrayObject();
        $repository = $this->createStub(PremiumProxyRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $repository->method('save')->willReturnCallback(
            static function (PremiumProxy $proxy) use ($saved): void {
                $saved->append($proxy);
            },
        );
        $secretBox = new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $registrar = new PremiumProxyRegistrar($repository, $secretBox);

        $proxy = $registrar->add('user:secret@proxy.example.com:8080');

        $this->assertSame('proxy.example.com:8080', $proxy->getHostPort());
        $this->assertSame(
            'http://user:secret@proxy.example.com:8080',
            $secretBox->decrypt((string) $proxy->getEncryptedUrl()),
        );
    }

    public function testAddRejectsInvalidUrlWithoutEchoingItInException(): void
    {
        $repository = $this->createStub(PremiumProxyRepository::class);
        $secretBox = new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $registrar = new PremiumProxyRegistrar($repository, $secretBox);
        $invalid = 'http://user:secret-pass@proxy.example.com';

        try {
            $registrar->add($invalid);
            $this->fail('Expected invalid URL to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('Missing host:port after the @.', $exception->getMessage());
            $this->assertStringNotContainsString('secret-pass', $exception->getMessage());
            $this->assertStringNotContainsString($invalid, $exception->getMessage());
        }
    }

    public function testAddRejectsTooLongLabel(): void
    {
        $repository = $this->createMock(PremiumProxyRepository::class);
        $repository->expects($this->never())->method('save');
        $secretBox = new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $registrar = new PremiumProxyRegistrar($repository, $secretBox);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Label must be at most 100 characters.');

        $registrar->add('user:secret@proxy.example.com:8080', str_repeat('a', 101));
    }

    public function testAddMapsMissingKeyToClearMessageWithoutSecrets(): void
    {
        $repository = $this->createMock(PremiumProxyRepository::class);
        $repository->expects($this->never())->method('findOneBy');
        $repository->expects($this->never())->method('save');

        $secretBox = $this->getMockBuilder(SecretBox::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['encrypt'])
            ->getMock();
        $secretBox->expects($this->once())->method('encrypt')->willThrowException(
            new \RuntimeException('PREMIUM_PROXY_KEY is not set. Generate one with: php -r ...'),
        );

        $registrar = new PremiumProxyRegistrar($repository, $secretBox);

        try {
            $registrar->add('user:secret-pass@proxy.example.com:8080');
            $this->fail('Expected missing key to be rejected.');
        } catch (PremiumProxyEncryptionException $exception) {
            $this->assertSame(
                'Could not store the proxy: encryption key PREMIUM_PROXY_KEY is not configured.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('secret-pass', $exception->getMessage());
            $this->assertStringNotContainsString('user:secret-pass', $exception->getMessage());
        }
    }

    public function testAddMapsInvalidKeyToClearMessageWithoutSecrets(): void
    {
        $repository = $this->createMock(PremiumProxyRepository::class);
        $repository->expects($this->never())->method('save');

        $secretBox = $this->getMockBuilder(SecretBox::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['encrypt'])
            ->getMock();
        $secretBox->expects($this->once())->method('encrypt')->willThrowException(
            new \RuntimeException('PREMIUM_PROXY_KEY must be base64-encoded 32 bytes.'),
        );

        $registrar = new PremiumProxyRegistrar($repository, $secretBox);

        try {
            $registrar->add('user:secret-pass@proxy.example.com:8080');
            $this->fail('Expected invalid key to be rejected.');
        } catch (PremiumProxyEncryptionException $exception) {
            $this->assertSame(
                'Could not store the proxy: encryption key PREMIUM_PROXY_KEY is invalid.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('secret-pass', $exception->getMessage());
        }
    }
}
