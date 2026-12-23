<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Entity\PremiumProxy;
use App\Proxy\PremiumProxySelector;
use App\Repository\PremiumProxyRepository;
use App\Service\SecretBox;
use PHPUnit\Framework\TestCase;

final class PremiumProxySelectorTest extends TestCase
{
    private const KEY = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

    public function testDisabledSelectorSkipsRepositoryAndReturnsNull(): void
    {
        $repository = $this->createMock(PremiumProxyRepository::class);
        $repository->expects($this->never())->method('findEnabled');

        $selector = new PremiumProxySelector(
            $repository,
            new SecretBox(self::KEY),
            new FixedRandomSource([0.0]),
            false,
        );

        $this->assertFalse($selector->isEnabled());
        $this->assertNull($selector->select());
    }

    public function testSelectsEnabledProxyAndDecryptsOnlyWhenBuildingOption(): void
    {
        $box = new SecretBox(self::KEY);
        $plain = 'http://user:sup3rsecret@premium.example.com:8080';
        $first = (new PremiumProxy())
            ->setHostPort('premium.example.com:8080')
            ->setEncryptedUrl($box->encrypt($plain))
            ->setEnabled(true);
        $second = (new PremiumProxy())
            ->setHostPort('premium2.example.com:8080')
            ->setEncryptedUrl($box->encrypt('http://other.example.com:8080'))
            ->setEnabled(true);

        $repository = $this->createStub(PremiumProxyRepository::class);
        $repository->method('findEnabled')->willReturn([$first, $second]);

        $selector = new PremiumProxySelector(
            $repository,
            $box,
            new FixedRandomSource([0.75]),
            true,
        );

        $selected = $selector->select();
        $this->assertSame($second, $selected);
        $this->assertStringNotContainsString('sup3rsecret', (string) $first->getEncryptedUrl());
        $this->assertStringNotContainsString('premium2.example.com', (string) $second->getEncryptedUrl());
        $this->assertSame('http://other.example.com:8080', $selector->buildProxyOption($second));
    }

    public function testBuildProxyOptionPreservesSocks5SchemeAndDefaultsSchemeLessUrls(): void
    {
        $box = new SecretBox(self::KEY);
        $selector = new PremiumProxySelector(
            $this->createStub(PremiumProxyRepository::class),
            $box,
            new FixedRandomSource([0.0]),
            true,
        );

        $socks = (new PremiumProxy())
            ->setHostPort('socks.example.com:1080')
            ->setEncryptedUrl($box->encrypt('socks5://user:pass@socks.example.com:1080'))
            ->setEnabled(true);
        $schemeLess = (new PremiumProxy())
            ->setHostPort('plain.example.com:8080')
            ->setEncryptedUrl($box->encrypt('user:pass@plain.example.com:8080'))
            ->setEnabled(true);

        $this->assertSame('socks5://user:pass@socks.example.com:1080', $selector->buildProxyOption($socks));
        $this->assertSame('http://user:pass@plain.example.com:8080', $selector->buildProxyOption($schemeLess));
    }

    public function testDecryptFailureMessageDoesNotLeakCiphertextOrPlaintext(): void
    {
        $box = new SecretBox(self::KEY);
        $wrongBox = new SecretBox(base64_encode(str_repeat("\x01", 32)));
        $proxy = (new PremiumProxy())
            ->setHostPort('premium.example.com:8080')
            ->setEncryptedUrl($wrongBox->encrypt('http://user:sup3rsecret@premium.example.com:8080'));

        $selector = new PremiumProxySelector(
            $this->createStub(PremiumProxyRepository::class),
            $box,
            new FixedRandomSource([0.0]),
            true,
        );

        try {
            $selector->buildProxyOption($proxy);
            $this->fail('Expected decryption failure.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Unable to decrypt premium proxy credentials', $exception->getMessage());
            $this->assertStringNotContainsString('sup3rsecret', $exception->getMessage());
            $this->assertStringNotContainsString((string) $proxy->getEncryptedUrl(), $exception->getMessage());
        }
    }
}
