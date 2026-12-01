<?php

namespace App\Domains\Production\Support;

use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * QU-02 (user 2026-12-01): an e-signature is the signer's own login password. It is checked against the logged-in
 * user's password before the signed action runs; the record keeps only a hash of who signed and when, never the password.
 */
final class ESignature
{
    public const HINT = 'Your e-signature is your login password.';

    public static function verify(?string $entered): void
    {
        $user = auth()->user();

        if (!$user || $entered === null || $entered === '' || !Hash::check($entered, (string) $user->getAuthPassword())) {
            throw ValidationException::withMessages([
                'esignature' => 'E-signature does not match your login password.',
            ]);
        }
    }
}
