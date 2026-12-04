<?php

namespace App\Enums;

enum YandexSearchApiDeferredOrderStatus: string
{
    case Ordered = 'ordered';
    case Done = 'done';
    case Failed = 'failed';
}
