<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\SecretBox;
use PHPUnit\Framework\TestCase;

final class SecretBoxTest extends TestCase
{
    public function testRoundtrip(): void
    {
        $box = new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $plaintext = 'http://user:pass@gate.example.com:7777';

        $encrypted = $box->encrypt($plaintext);

        $this->assertNotSame($plaintext, $encrypted);
        $this->assertSame($plaintext, $box->decrypt($encrypted));
    }

    public function testEncryptionUsesRandomNonce(): void
    {
        $box = new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));

        $this->assertNotSame($box->encrypt('same'), $box->encrypt('same'));
    }

    public function testEmptyKeyThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PREMIUM_PROXY_KEY is not set');

        new SecretBox('');
    }

    public function testMissingKeyThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PREMIUM_PROXY_KEY is not set');

        new SecretBox(null);
    }

    public function testWrongKeyLengthThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PREMIUM_PROXY_KEY must be base64-encoded 32 bytes');

        new SecretBox(base64_encode('too-short'));
    }

    public function testDecryptWithDifferentKeyThrows(): void
    {
        $boxA = new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $boxB = new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $encrypted = $boxA->encrypt('secret');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to decrypt value');

        $boxB->decrypt($encrypted);
    }
}
