<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * « Voir les rapports » ouvre désormais les PDF : il doit pouvoir se cocher.
     * Rangé dans le module « admin », il n'apparaissait pas dans la page Rôles.
     */
    public function up(): void
    {
        Permission::updateOrCreate(['slug' => 'reports.view'], [
            'name' => 'Voir les rapports',
            'description' => 'Peut ouvrir les rapports : financier, bénéfices, TVA, journaux, classements, créances, stock',
            'module' => 'reports',
            'action' => 'view',
        ]);
    }

    public function down(): void
    {
        // Rien : ce droit existait déjà et reste attribué aux mêmes rôles.
    }
};
