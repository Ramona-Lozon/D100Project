<?php

namespace App\Security;

/**
 * Time-based one-time passwords (RFC 6238, the codes in Google Authenticator, Authy, 1Password…):
 * HMAC-SHA1 over 30-second steps, 6 digits, base32 secrets. Checked against the RFC's own test vectors.
 */
class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const PERIOD = 30;

    public const DIGITS = 6;

    /** A new random secret: 160 bits, base32 (32 characters). */
    public static function secret(): string
    {
        return self::base32(random_bytes(20));
    }

    /** The code for a given moment (default now). */
    public static function code(string $secret, ?int $time = null, int $digits = self::DIGITS): string
    {
        return self::hotp(self::unbase32($secret), intdiv($time ?? time(), self::PERIOD), $digits);
    }

    /**
     * Does the code match now, or one step either side (clock drift)? Returns the matching time step so the
     * caller can refuse the same code twice; null when it doesn't match.
     */
    public static function verify(string $secret, string $code, ?int $time = null, int $window = 1): ?int
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== self::DIGITS) {
            return null;
        }
        $key = self::unbase32($secret);
        $step = intdiv($time ?? time(), self::PERIOD);
        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals(self::hotp($key, $step + $i), $code)) {
                return $step + $i;
            }
        }

        return null;
    }

    /** otpauth:// link that authenticator apps read from a QR code. */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer).':'.rawurlencode($account);

        return "otpauth://totp/{$label}?".http_build_query(['secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => self::DIGITS, 'period' => self::PERIOD], '', '&', PHP_QUERY_RFC3986);
    }

    /** RFC 4226 HOTP: the code for one counter value. */
    public static function hotp(string $key, int $counter, int $digits = self::DIGITS, string $algo = 'sha1'): string
    {
        $hash = hash_hmac($algo, pack('J', $counter), $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function base32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function unbase32(string $text): string
    {
        $text = strtoupper(preg_replace('/[\s=-]/', '', $text));
        $bits = '';
        foreach (str_split($text) as $ch) {
            $i = strpos(self::ALPHABET, $ch);
            if ($i === false) {
                return '';
            }
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
