<?php

namespace App\Services;

use Illuminate\Support\Str;

class AffiliateLinkCode
{
    public static function generate(): string
    {
        return Str::random(5);
    }
}
