<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Réglages généraux gardés en base, et non plus dans le cache que chaque mise à jour vide.
 */
return new class extends Migration
{
    /** Modules dont la case fermait déjà un écran : eux seuls gardent leur réglage. */
    private const WORKING = ['sales', 'pos', 'stock', 'hr', 'accounting', 'invitations'];

    public function up(): void
    {
        if (! Schema::hasTable('system_settings')) {
            Schema::create('system_settings', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->json('value')->nullable();
                $table->timestamps();
            });
        }

        $global = $this->keepWorking(Cache::get('global_features_settings') ?? []);
        if ($global !== []) {
            DB::table('system_settings')->updateOrInsert(
                ['key' => 'global_features_settings'],
                ['value' => json_encode($global), 'created_at' => now(), 'updated_at' => now()],
            );
        }
        Cache::forget('system_setting.global_features_settings');
        app()->forgetInstance('system_setting.global_features_settings');

        // Les autres cases étaient sans effet et vont en avoir un : elles repartent
        // allumées, pour qu'aucun écran ne disparaisse à la mise à jour.
        foreach (DB::table('companies')->whereNotNull('settings')->get(['id', 'settings']) as $company) {
            $settings = json_decode($company->settings, true);
            if (! is_array($settings) || ! is_array($settings['modules'] ?? null)) {
                continue;
            }
            $settings['modules'] = $this->keepWorking($settings['modules']);
            if ($settings['modules'] === []) {
                unset($settings['modules']);
            }
            DB::table('companies')->where('id', $company->id)->update(['settings' => $settings === [] ? null : json_encode($settings)]);
            Cache::forget("company.{$company->id}.settings");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('system_settings');
    }

    private function keepWorking(array $modules): array
    {
        return array_intersect_key($modules, array_flip(self::WORKING));
    }
};
