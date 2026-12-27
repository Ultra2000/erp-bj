<?php

namespace App\Support;

/** Écriture des nombres dans les documents : même présentation partout. */
class Num
{
    /** Montant sans centimes : « 11 800 FCFA ». */
    public static function money($value, ?string $currency = null): string
    {
        return self::amount($value) . ' ' . self::currency($currency);
    }

    /** Montant seul, pour les colonnes de tableau : « 11 800 ». */
    public static function amount($value): string
    {
        return number_format(round((float) $value), 0, ',', ' ');
    }

    /** Quantité avec seulement les décimales utiles : « 5 », « 1,5 », « 4 998,5 ». */
    public static function qty($value): string
    {
        $text = number_format((float) $value, 3, ',', ' ');
        $text = rtrim(rtrim($text, '0'), ',');

        return $text === '-0' ? '0' : $text;
    }

    public static function percent($value, int $decimals = 1): string
    {
        return number_format((float) $value, $decimals, ',', ' ') . ' %';
    }

    public static function currency(?string $currency = null): string
    {
        return in_array($currency, [null, '', 'XOF', 'XAF', 'FCFA'], true) ? 'FCFA' : $currency;
    }
}
