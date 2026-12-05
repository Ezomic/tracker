<?php

declare(strict_types=1);

namespace App\Enums;

enum DocsSkipReason: string
{
    case TooLarge = 'too_large';
    case NotUtf8 = 'not_utf8';
    case Binary = 'binary';
}
