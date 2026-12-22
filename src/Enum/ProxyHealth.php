<?php

declare(strict_types=1);

namespace App\Enum;

enum ProxyHealth: string
{
    case HEALTHY = 'healthy';
    case COOLING = 'cooling';
    case DEAD = 'dead';
}
