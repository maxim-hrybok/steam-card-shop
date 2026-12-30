<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\KeyCryptoService;
use PHPUnit\Framework\TestCase;

final class KeyCryptoServiceTest extends TestCase
{
    private const TEST_ENCRYPTION_SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const TEST_HASH_PEPPER = 'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210';

    private KeyCryptoService $crypto;

    protected function setUp(): void
    {
        $this->crypto = new KeyCryptoService(
            self::TEST_ENCRYPTION_SECRET,
            self::TEST_HASH_PEPPER
        );
    }

    public function testEncryptDecryptRoundTripAndMask(): void
    {
        $payload = $this->crypto->encrypt('  ab12c-de34f-56789-7f9a  ');

        $decrypted = $this->crypto->decrypt(
            $payload->keyCiphertext,
            $payload->encryptionIv,
            $payload->authTag
        );

        $this->assertSame('AB12C-DE34F-56789-7F9A', $decrypted);
        $this->assertSame('****-****-****-7F9A', $payload->keyMask);
        $this->assertSame(64, strlen($payload->keyHash));
    }

    public function testSameKeyProducesDifferentCiphertextButSameHash(): void
    {
        $first = $this->crypto->encrypt('STEAM-12345-67890-ABCDE');
        $second = $this->crypto->encrypt('steam-12345-67890-abcde');

        // fresh random IV ensures ciphertext is never deterministic
        $this->assertNotSame($first->encryptionIv, $second->encryptionIv);
        $this->assertNotSame($first->keyCiphertext, $second->keyCiphertext);

        // deterministic HMAC-SHA256 enables UNIQUE deduplication in PostgreSQL
        $this->assertSame($first->keyHash, $second->keyHash);
    }

    public function testTamperedCiphertextFailsGcmVerification(): void
    {
        $payload = $this->crypto->encrypt('STEAM-12345-67890-ABCDE');

        $tampered = $payload->keyCiphertext;
        if ($tampered[0] === 'A') {
            $tampered[0] = 'B';
        } else {
            $tampered[0] = 'A';
        }

        $this->expectException(\RuntimeException::class);
        $this->crypto->decrypt($tampered, $payload->encryptionIv, $payload->authTag);
    }

    public function testInvalidEncryptionSecretLengthThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new KeyCryptoService('abcd', self::TEST_HASH_PEPPER);
    }
}