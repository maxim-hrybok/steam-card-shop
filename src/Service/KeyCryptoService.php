<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\EncryptedKeyPayload;

final class KeyCryptoService
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;

    private readonly string $encryptionKey;
    private readonly string $hashPepper;

    public function __construct(string $encryptionSecretHex, string $hashPepperHex)
    {
        $key = hex2bin($encryptionSecretHex);
        $pepper = hex2bin($hashPepperHex);

        if ($key === false || strlen($key) !== 32) {
            throw new \InvalidArgumentException('APP_KEY_ENCRYPTION_SECRET must be a 64-character hex string (32 bytes).');
        }
        if ($pepper === false || strlen($pepper) < 16) {
            throw new \InvalidArgumentException('APP_KEY_HASH_PEPPER must be a valid hex string of at least 16 bytes.');
        }

        $this->encryptionKey = $key;
        $this->hashPepper = $pepper;
    }

    public function encrypt(string $plaintextKey): EncryptedKeyPayload
    {
        $normalized = $this->normalize($plaintextKey);
        if ($normalized === '') {
            throw new \InvalidArgumentException('Activation key cannot be empty.');
        }

        // generate a cryptographically secure random 96-bit IV for every key
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $normalized,
            self::CIPHER,
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new \RuntimeException('Failed to encrypt activation key with AES-256-GCM.');
        }

        return new EncryptedKeyPayload(
            $this->computeHash($normalized),
            $ciphertext,
            $iv,
            $tag,
            $this->maskKey($normalized),
        );
    }

    public function decrypt(string $ciphertext, string $iv, string $authTag): string
    {
        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $authTag
        );

        if ($plaintext === false) {
            throw new \RuntimeException('Failed to decrypt activation key: ciphertext or auth tag is invalid.');
        }

        return $plaintext;
    }

    public function computeHash(string $plaintextKey): string
    {
        // deterministic keyed hash for UNIQUE deduplication without exposing plaintext
        return hash_hmac('sha256', $this->normalize($plaintextKey), $this->hashPepper);
    }

    public function maskKey(string $plaintextKey): string
    {
        $normalized = $this->normalize($plaintextKey);
        if (strlen($normalized) > 4) {
            $suffix = substr($normalized, -4);
        } else {
            $suffix = $normalized;
        }

        return '****-****-****-' . $suffix;
    }

    private function normalize(string $key): string
    {
        return strtoupper(trim($key));
    }
}