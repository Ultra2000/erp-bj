<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Référence donnée par la caisse à chaque opération : si la connexion coupe,
 * la caisse renvoie la même référence et l'opération n'est jamais comptée deux fois.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales', 'payments'] as $name) {
            if (Schema::hasColumn($name, 'pos_reference')) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) {
                $table->string('pos_reference', 64)->nullable();
                $table->unique(['company_id', 'pos_reference']);
            });
        }
    }

    public function down(): void
    {
        foreach (['sales', 'payments'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['company_id', 'pos_reference']);
                $table->dropColumn('pos_reference');
            });
        }
    }
};
