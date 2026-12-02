<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class EncryptedKeyPayload
{
    public function __construct(
        public string $keyHash,
        public string $keyCiphertext,
        public string $encryptionIv,
        public string $authTag,
        public string $keyMask,
    ) {
    }
}