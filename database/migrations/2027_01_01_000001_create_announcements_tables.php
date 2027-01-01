<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Annonces écrites dans /system et affichées en haut du tableau de bord des boutiques.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('announcements')) {
            Schema::create('announcements', function (Blueprint $table) {
                $table->id();
                // Vide : toutes les entreprises
                $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
                $table->string('title', 120);
                $table->text('message')->nullable();
                $table->string('style', 20)->default('info');
                $table->string('button_label', 30)->nullable();
                $table->date('starts_on');
                $table->date('ends_on')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });

            // Les vœux sont prêts ; ils s'arrêtent tout seuls après le 10 janvier.
            DB::table('announcements')->insert([
                'title' => 'Heureuse année 2027, {nom} !',
                'message' => "Toute l'équipe FRECORP souhaite à {boutique} une année pleine de bonnes ventes, de santé et de réussite.\nMerci de votre confiance.",
                'style' => 'fete',
                'button_label' => 'Merci !',
                'starts_on' => '2027-01-01',
                'ends_on' => '2027-01-10',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (! Schema::hasTable('announcement_reads')) {
            Schema::create('announcement_reads', function (Blueprint $table) {
                $table->id();
                $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamp('seen_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->unique(['announcement_id', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_reads');
        Schema::dropIfExists('announcements');
    }
};
