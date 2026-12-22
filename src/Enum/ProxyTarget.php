<?php

declare(strict_types=1);

namespace App\Enum;

enum ProxyTarget: string
{
    case WILLHABEN_SEARCH = 'willhaben_search';
    case WILLHABEN_IMAGE = 'willhaben_image';
    case IMMOSCOUT_SEARCH = 'immoscout_search';
    case IMMOSCOUT_IMAGE = 'immoscout_image';
    case DIRECT_IMAGE = 'direct_image';
    case NEUTRAL = 'neutral';
}
