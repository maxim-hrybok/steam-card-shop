<?php

declare(strict_types=1);

namespace App\Enum;

enum ActivationKeyStatus: string
{
    case AVAILABLE = 'AVAILABLE';
    case RESERVED = 'RESERVED';
    case ALLOCATED = 'ALLOCATED';
    case REVOKED = 'REVOKED';
}