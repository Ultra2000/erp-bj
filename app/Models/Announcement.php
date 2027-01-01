<?php

namespace App\Models;

use App\Support\DateHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

/**
 * Annonce écrite dans /system, montrée en haut du tableau de bord jusqu'à ce que chacun la ferme.
 * Sans entreprise, elle s'adresse à toutes.
 */
class Announcement extends Model
{
    public const STYLES = [
        'fete' => 'Fête (bleu nuit et or, avec confettis)',
        'info' => 'Information (bleu)',
        'alerte' => 'Alerte (orange)',
    ];

    protected $fillable = [
        'company_id',
        'title',
        'message',
        'style',
        'button_label',
        'starts_on',
        'ends_on',
        'is_active',
    ];

    protected $attributes = [
        'style' => 'info',
        'is_active' => true,
    ];

    protected $casts = [
        'starts_on' => 'date:Y-m-d',
        'ends_on' => 'date:Y-m-d',
        'is_active' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** Les personnes qui ont vu l'annonce. */
    public function readers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'announcement_reads')->withPivot('seen_at', 'closed_at');
    }

    /** Annonces du jour, à l'heure locale : le dernier jour compte en entier. */
    public function scopeOnline(Builder $query): Builder
    {
        $today = DateHelper::now()->toDateString();

        return $query->where('is_active', true)
            ->whereDate('starts_on', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today));
    }

    /** Annonces que cette personne doit encore voir dans cette entreprise. */
    public function scopeFor(Builder $query, User $user, Company $company): Builder
    {
        return $query->online()
            ->where(fn (Builder $q) => $q->whereNull('company_id')->orWhere('company_id', $company->id))
            ->whereDoesntHave('readers', fn (Builder $q) => $q
                ->where('users.id', $user->id)
                ->whereNotNull('announcement_reads.closed_at'));
    }

    /** Note la première ouverture. Vrai une seule fois par personne : c'est là que partent les confettis. */
    public function markSeenBy(User $user): bool
    {
        return DB::table('announcement_reads')->insertOrIgnore([
            'announcement_id' => $this->id,
            'user_id' => $user->id,
            'seen_at' => now(),
        ]) > 0;
    }

    public function closeFor(User $user): void
    {
        $this->markSeenBy($user);
        DB::table('announcement_reads')
            ->where('announcement_id', $this->id)
            ->where('user_id', $user->id)
            ->whereNull('closed_at')
            ->update(['closed_at' => now()]);
    }

    public function status(): string
    {
        $today = DateHelper::now()->toDateString();

        return match (true) {
            ! $this->is_active => 'Arrêtée',
            $this->starts_on->toDateString() > $today => 'Programmée',
            $this->ends_on && $this->ends_on->toDateString() < $today => 'Terminée',
            default => 'En ligne',
        };
    }

    /** Remplace {nom} et {boutique} par ceux de la personne qui lit. */
    public static function personalize(?string $text, string $name, string $company): string
    {
        return strtr((string) $text, ['{nom}' => $name, '{boutique}' => $company]);
    }
}
