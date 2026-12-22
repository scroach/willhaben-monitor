<?php

declare(strict_types=1);

namespace App\Proxy;

enum PremiumBudgetStatus: string
{
    case OK = 'ok';
    case WARNING = 'warning';
    case EXHAUSTED = 'exhausted';
}
