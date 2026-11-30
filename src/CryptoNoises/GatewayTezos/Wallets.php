<?php

namespace CryptoNoises\GatewayTezos;

use CryptoNoises\Networks\Tezos\Services\TezosDomains;
use CryptoNoisesTezos\Core\TezosAddress;
use CryptoNoisesTezos\Models;

class Wallets
{
    public static function GetWalletPublicName(string $profileAddress): ?string
    {
        $profileAdid = TezosAddress::GetAdidByAddress($profileAddress);

        if ($profileAdid === null)
            return null;

        // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

        // The name registered on Teia / hic et nunc (SUBJKT), as teia.art shows it
        if (($subjkt = self::SubjktName($profileAddress)) !== null)
            return $subjkt;

        // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

        $itemTzkt = Models\ProfilesTzkt::model()->getItem($profileAdid);

        if ($itemTzkt && $itemTzkt['alias'])
            return $itemTzkt['alias'];

        // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

        $domain = TezosDomains::GetDomainByAddress($profileAddress);

        if ($domain)
            return $domain;

        // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

        return null;
    }

    /** The address's name in the SUBJKT registry, from its indexed bigmap; null when it has none */
    private static function SubjktName(string $address): ?string
    {
        $exkeyId = Models\BigmapKeysAddress::model()->getIdByValue($address);

        if ($exkeyId === null)
            return null;

        $value = \CryptoCore\Vss\Vss::dbTezos()->queryScalar("SELECT value FROM bigmap_data_basic
            WHERE bigmap = :bigmap AND exkey = :exkey AND state = 'active'",
            ['bigmap' => \CryptoCore\Setapp\Teia::Bigmap_SubjktRegistries, 'exkey' => -$exkeyId]);

        $hex  = is_string($value) ? json_decode($value, true) : null;
        $name = is_string($hex) && ctype_xdigit($hex) && strlen($hex) % 2 == 0 ? trim((string) hex2bin($hex)) : '';

        return $name !== '' && mb_check_encoding($name, 'UTF-8') ? mb_substr($name, 0, 64) : null;
    }

    public static function GetWalletBalance(string $address): ?int
    {
        $data = \CryptoNoisesTezos\Vendors\Tzkt::GetAccountDetails($address);
        return $data ? $data['balance'] : null;
    }
}
