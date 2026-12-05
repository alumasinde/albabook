<?php

declare(strict_types=1);

namespace App\Shared\Support;

/**
 * Cryptographically secure tokens and their storage hashes.
 *
 * Rule used across AlbaBook: hand the plaintext token to the user once, store
 * only its SHA-256 hash (reset links, invitations, hold tokens, booking
 * management links — booking-engine.md §15).
 */
final class TokenGenerator
{
    /** URL-safe random token with $bytes of entropy (default 32 bytes = 256 bits). */
    public function randomToken(int $bytes = 32): string
    {
        if ($bytes < 16) {
            throw new \InvalidArgumentException('Tokens need at least 16 bytes of entropy.');
        }

        return self::base64Url(random_bytes($bytes));
    }

    /** Six-digit numeric OTP (auth.md §11). */
    public function numericCode(int $digits = 6): string
    {
        return str_pad((string) random_int(0, 10 ** $digits - 1), $digits, '0', STR_PAD_LEFT);
    }

    public static function base64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    /** "base64:..." application key for .env. */
    public static function generateAppKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }
}
