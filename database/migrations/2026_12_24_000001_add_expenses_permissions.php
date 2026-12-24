<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Droits du module Dépenses. Aucun rôle ne les reçoit d'office : les
     * administrateurs y ont déjà accès, et choisissent à qui les donner.
     */
    public function up(): void
    {
        $permissions = [
            ['name' => 'Voir les dépenses', 'slug' => 'expenses.view', 'description' => 'Peut consulter les dépenses de l\'entreprise', 'module' => 'expenses', 'action' => 'view'],
            ['name' => 'Gérer les dépenses', 'slug' => 'expenses.manage', 'description' => 'Peut créer/modifier les dépenses et catégories', 'module' => 'expenses', 'action' => 'manage'],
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
