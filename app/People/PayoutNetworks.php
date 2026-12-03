<?php

namespace App\People;

use App\Crypto\Address;

/**
 * The networks a person can be paid on in crypto — for now those the
 * company pays from: TRON and Ethereum. Keys are chain keys of
 * config/crypto.php, so a payout address compares with wallet transfers.
 * The portal form lists the same ones (components/people/payout-form.tsx).
 */
final class PayoutNetworks
{
    public const KEYS = ['tron', 'ethereum'];

    /** The address in its canonical form, or null if it isn't one on this network. */
    public static function normalize(string $network, string $address): ?string
    {
        $family = config("crypto.chains.{$network}.family");

        return is_string($family) ? Address::normalize($family, $address) : null;
    }

    /** A stored network as one of our keys; older free text ("TRC20", "ETH"…) maps too. */
    public static function key(?string $value): ?string
    {
        $v = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $value));

        return match (true) {
            in_array($v, ['tron', 'trx', 'trc20'], true) => 'tron',
            in_array($v, ['ethereum', 'eth', 'erc20'], true) => 'ethereum',
            default => null,
        };
    }
}
