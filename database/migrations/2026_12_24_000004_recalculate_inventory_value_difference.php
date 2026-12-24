<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les inventaires incomplets affichaient les produits non comptés comme perdus.
 * Seul ce chiffre affiché est recalculé : ni les comptages ni le stock ne changent.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('inventories')
            ->whereColumn('items_counted', '<', 'total_items')
            ->orderBy('id')
            ->pluck('id')
            ->each(fn ($id) => DB::table('inventories')->where('id', $id)->update([
                'value_difference' => DB::table('inventory_items')->where('inventory_id', $id)->where('is_counted', true)->sum('value_difference'),
            ]));
    }

    public function down(): void
    {
        // Rien à défaire : l'ancien chiffre était faux
    }
};
