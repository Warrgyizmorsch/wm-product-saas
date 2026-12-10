<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Message for a catch-all API error response (BUG-PUR-SEC-01).
 *
 * Intentional business-rule exceptions (InvalidArgumentException / DomainException) keep their
 * message, since the caller needs it. Anything else is logged in full and the client gets only a
 * generic line, so model class names, SQL and file paths never reach the JSON. With APP_DEBUG on
 * the raw message is returned as before.
 */
class ApiError
{
    public static function message(Throwable $e, string $fallback): string
    {
        Log::error($fallback, ['exception' => $e]);

        if (config('app.debug') || $e instanceof \InvalidArgumentException || $e instanceof \DomainException) {
            return $fallback . ': ' . $e->getMessage();
        }

        return $fallback . '.';
    }
}
