<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Enum\ProxyOutcome;

enum FailureKind: string
{
    case NETWORK = 'network';
    case BLOCKED = 'blocked';

    public static function fromOutcome(ProxyOutcome $outcome): self
    {
        return $outcome === ProxyOutcome::BLOCKED ? self::BLOCKED : self::NETWORK;
    }
}
