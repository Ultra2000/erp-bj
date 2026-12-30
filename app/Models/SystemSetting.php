<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * Réglage valable pour toute l'application, gardé en base.
 *
 * Le cache n'en est qu'une copie : le vider (optimize:clear à chaque mise à jour)
 * ne fait rien perdre.
 */
class SystemSetting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value'];

    protected $casts = ['value' => 'array'];

    public static function read(string $key): array
    {
        // Lu pour chaque entrée du menu : une seule fois par page, le cache pouvant être en base
        $memo = "system_setting.{$key}";
        if (app()->bound($memo)) {
            return app($memo);
        }

        try {
            $value = Cache::rememberForever($memo, fn () => static::find($key)?->value ?? []);
        } catch (QueryException) {
            // Code mis à jour avant la migration : l'application doit continuer de marcher
            $value = Cache::get($key, []);
        }

        return app()->instance($memo, $value);
    }

    public static function write(string $key, array $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget("system_setting.{$key}");
        app()->forgetInstance("system_setting.{$key}");
    }
}
