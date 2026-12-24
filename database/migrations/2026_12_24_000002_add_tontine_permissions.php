<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Droits de la tontine, jusqu'ici créés par le seeder seulement.
     * Aucun rôle ne les reçoit d'office, et les attributions existantes restent.
     */
    public function up(): void
    {
        $permissions = [
            ['name' => 'Gérer la tontine / épargne', 'slug' => 'tontine.manage', 'description' => 'Peut enregistrer des dépôts et retraits d\'épargne', 'module' => 'tontine', 'action' => 'manage'],
            ['name' => 'Collecter la tontine (terrain)', 'slug' => 'tontine.collect', 'description' => 'Tontinier : peut enregistrer des dépôts pour les épargnants de ses zones', 'module' => 'tontine', 'action' => 'create'],
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['slug' => $permission['slug']], $permission);
        }
    }

    public function down(): void
    {
        // Rien : ces droits ont pu être attribués à des rôles, ou créés par le seeder.
    }
};
