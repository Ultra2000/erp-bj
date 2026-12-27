<?php

namespace App\Support;

use Illuminate\Support\Carbon;

class DateHelper
{
    /**
     * Formate une date/heure dans le fuseau d'AFFICHAGE (config app.display_timezone),
     * les dates étant stockées en UTC. Retourne '' pour une valeur vide.
     *
     * @param  \Carbon\CarbonInterface|\DateTimeInterface|string|null  $value
     */
    public static function fmt($value, string $format = 'd/m/Y à H:i'): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            $date = $value instanceof \DateTimeInterface
                ? Carbon::instance($value instanceof Carbon ? $value : Carbon::parse($value))
                : Carbon::parse($value);
        } catch (\Throwable $e) {
            return '';
        }

        return $date->copy()
            ->timezone(config('app.display_timezone', 'Africa/Porto-Novo'))
            ->format($format);
    }

    public static function timezone(): string
    {
        return config('app.display_timezone', 'Africa/Porto-Novo');
    }

    /** Maintenant, à l'heure locale : à utiliser pour proposer « aujourd'hui » ou « ce mois ». */
    public static function now(): Carbon
    {
        return Carbon::now(self::timezone());
    }

    /**
     * Période en heure LOCALE : du premier jour 00:00:00 au dernier jour 23:59:59.
     * Une date absente ou illisible reprend la valeur par défaut (mois en cours, aujourd'hui) ;
     * deux dates inversées sont remises dans l'ordre.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function days(?string $startDate, ?string $endDate, ?Carbon $defaultStart = null): array
    {
        $start = self::localDay($startDate) ?? ($defaultStart ?? self::now()->startOfMonth());
        $end = self::localDay($endDate) ?? self::now();

        if ($start->gt($end)) {
            [$start, $end] = [$end, $start];
        }

        return [$start->copy()->startOfDay(), $end->copy()->endOfDay()];
    }

    /**
     * Mêmes bornes converties en UTC, pour chercher dans la base (créée en UTC) :
     * une vente faite à 00 h 30 au Bénin est bien comptée ce jour-là.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function utcBounds(?string $startDate, ?string $endDate): array
    {
        [$start, $end] = self::days($startDate, $endDate);

        return [$start->utc(), $end->utc()];
    }

    private static function localDay(?string $date): ?Carbon
    {
        if (! $date || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::createFromFormat('!Y-m-d', "{$m[1]}-{$m[2]}-{$m[3]}", self::timezone());
    }
}
