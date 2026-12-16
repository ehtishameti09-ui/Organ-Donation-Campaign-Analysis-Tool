<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /** Largest page a list endpoint will return; the frontend asks for pages until it has everyone. */
    public const MAX_PER_PAGE = 500;

    /** ?per_page=… clamped to 1..MAX_PER_PAGE (default 25). */
    protected static function perPage(Request $request, int $default = 25): int
    {
        return max(1, min(self::MAX_PER_PAGE, $request->integer('per_page', $default)));
    }
}
