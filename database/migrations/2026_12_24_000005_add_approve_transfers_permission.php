<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/** « Approuver » est désormais exigé pour approuver un transfert : il doit être cochable dans la page Rôles. */
return new class extends Migration
{
    public function up(): void
    {
        Permission::firstOrCreate(['slug' => 'transfers.approve'], [
            'name' => 'Approuver des transferts',
            'description' => 'Peut approuver les transferts',
            'module' => 'transfers',
            'action' => 'update',
        ]);
    }

    public function down(): void
    {
        // Le droit existait déjà sur certaines installations : on ne le retire pas
    }
};
