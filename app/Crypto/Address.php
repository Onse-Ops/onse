<?php

namespace App\Crypto;

use Brick\Math\BigInteger;

/**
 * Address validation and normalisation.
 * EVM: 0x + 40 hex, stored lowercase. TRON: base58check of 0x41 + 20 bytes.
 */
final class Address
{
    private const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    public static function normalize(string $family, string $address): ?string
    {
        $address = trim($address);

        return match ($family) {
            'evm' => preg_match('/^0x[0-9a-fA-F]{40}$/', $address) ? strtolower($address) : null,
            'tron' => self::isTron($address) ? $address : null,
            default => null,
        };
    }

    public static function isTron(string $address): bool
    {
        $bytes = self::base58Decode($address);

        if ($bytes === null || strlen($bytes) !== 25 || $bytes[0] !== "\x41") {
            return false;
        }

        return substr($bytes, 21) === self::checksum(substr($bytes, 0, 21));
    }

    /** TRON hex form ("41…", 42 chars) → base58 "T…". */
    public static function tronFromHex(string $hex): ?string
    {
        $hex = strtolower(preg_replace('/^0x/', '', $hex) ?? '');
        if (strlen($hex) === 40) {
            $hex = '41'.$hex; // EVM-style 20 bytes without prefix
        }
        if (! preg_match('/^41[0-9a-f]{40}$/', $hex)) {
            return null;
        }

        $payload = (string) hex2bin($hex);

        return self::base58Encode($payload.self::checksum($payload));
    }

    /** Same address? (case-insensitive for EVM, exact for TRON). */
    public static function equals(string $a, string $b): bool
    {
        return stripos($a, '0x') === 0 || stripos($b, '0x') === 0 ? strcasecmp($a, $b) === 0 : $a === $b;
    }

    private static function checksum(string $payload): string
    {
        return substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);
    }

    private static function base58Encode(string $bytes): string
    {
        if ($bytes === '') {
            return '';
        }

        $number = BigInteger::fromBytes($bytes, false);
        $out = '';
        while ($number->isPositive()) {
            [$number, $remainder] = $number->quotientAndRemainder(58);
            $out = self::ALPHABET[$remainder->toInt()].$out;
        }
        // Leading zero bytes become leading '1's.
        for ($i = 0; $i < strlen($bytes) && $bytes[$i] === "\0"; $i++) {
            $out = '1'.$out;
        }

        return $out;
    }

    private static function base58Decode(string $text): ?string
    {
        if ($text === '' || strspn($text, self::ALPHABET) !== strlen($text)) {
            return null;
        }

        $number = BigInteger::zero();
        foreach (str_split($text) as $char) {
            $number = $number->multipliedBy(58)->plus((int) strpos(self::ALPHABET, $char));
        }

        $bytes = $number->isZero() ? '' : $number->toBytes(false);
        $leading = strspn($text, '1');

        return str_repeat("\0", $leading).$bytes;
    }
}
