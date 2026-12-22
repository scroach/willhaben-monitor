<?php

declare(strict_types=1);

namespace App\Enum;

enum ProxyOutcome: string
{
    case SUCCESS = 'success';
    case NETWORK_ERROR = 'network_error';
    case BLOCKED = 'blocked';
    case TARGET_ERROR = 'target_error';
}
