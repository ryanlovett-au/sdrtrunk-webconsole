<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Whether a request comes from a phone, whose console has settings of its own.
 */
class Device
{
    /**
     * Phone browsers say "Mobi" in their user agent; tablets and computers don't.
     */
    public static function isPhone(Request $request): bool
    {
        return str_contains((string) $request->userAgent(), 'Mobi');
    }
}
