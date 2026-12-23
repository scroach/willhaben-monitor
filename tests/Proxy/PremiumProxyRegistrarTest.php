<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Entity\PremiumProxy;
use App\Proxy\PremiumProxyRegistrar;
use App\Repository\PremiumProxyRepository;
use App\Service\SecretBox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PremiumProxyRegistrarTest extends TestCase
{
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
    }

    #[DataProvider('invalidUrls')]
    public function testInvalidUrlSamples(string $url): void
    {
        $this->assertFalse(PremiumProxyRegistrar::isValidUrl($url));
        $this->assertNull(PremiumProxyRegistrar::hostPortFromUrl($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUrls(): iterable
    {
        yield 'missing credentials' => ['http://proxy.example.com:8080'];
        yield 'only user' => ['http://user@proxy.example.com:8080'];
        yield 'empty password' => ['http://user:@proxy.example.com:8080'];
        yield 'missing port' => ['http://user:pass@proxy.example.com'];
        yield 'port zero' => ['http://user:pass@proxy.example.com:0'];
        yield 'port too large' => ['http://user:pass@proxy.example.com:65536'];
        yield 'bad scheme' => ['ftp://user:pass@proxy.example.com:21'];
        yield 'missing scheme' => ['user:pass@proxy.example.com:8080'];
        yield 'trailing path' => ['http://user:pass@proxy.example.com:8080/path'];
        yield 'whitespace' => ['http://user:pass@proxy.example.com:80 80'];
        yield 'at in password' => ['http://user:pa@ss@proxy.example.com:8080'];
        yield 'trailing newline' => ["http://user:pass@proxy.example.com:8080\n"];
        yield 'empty' => [''];
        yield 'slash in host' => ['http://user:pass@proxy/example.com:8080'];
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
            $this->assertStringNotContainsString('secret-pass', $exception->getMessage());
            $this->assertStringNotContainsString('@', $exception->getMessage());
        }
    }
}
