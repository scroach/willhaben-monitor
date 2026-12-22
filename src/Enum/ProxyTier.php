<?php

declare(strict_types=1);

namespace App\Enum;

enum ProxyTier: string
{
    case FREE = 'free';
    case PREMIUM = 'premium';
}
