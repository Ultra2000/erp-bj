<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Traits\HasRoles;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel; 
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class User extends Authenticatable implements FilamentUser, HasTenants
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, HasRoles, LogsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'is_active',
        'is_super_admin',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_active' => 'boolean',
        'is_super_admin' => 'boolean',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'is_active', 'is_super_admin'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('users')
            ->setDescriptionForEvent(fn(string $eventName) => "Utilisateur {$eventName}")
            ->dontLogIfAttributesChangedOnly(['updated_at', 'password', 'remember_token']);
    }

    protected static function booted(): void
    {
        // Supprimer un compte efface en cascade ses caisses, devis et bons de livraison :
        // refusé partout (écrans, page « profil »), il faut désactiver le compte.
        static::deleting(fn (User $user) => $user->hasWorked() ? false : null);
    }

    /**
     * Où cette personne laisse une trace de son travail.
     */
    private const WORK_COLUMNS = [
        'activity_log' => ['causer_id'],
        'cash_sessions' => ['user_id'],
        'sales' => ['created_by'],
        'payments' => ['created_by'],
        'quotes' => ['user_id'],
        'delivery_notes' => ['user_id'],
        'recurring_orders' => ['user_id'],
        'order_approvals' => ['requested_by', 'approved_by'],
        'purchases' => ['created_by'],
        'purchase_payments' => ['user_id', 'created_by'],
        'stock_movements' => ['user_id'],
        'stock_transfers' => ['requested_by', 'approved_by', 'shipped_by', 'received_by'],
        'inventories' => ['created_by', 'validated_by'],
        'inventory_items' => ['counted_by'],
        'savings_transactions' => ['created_by'],
        'expenses' => ['user_id', 'created_by'],
        'accounting_entries' => ['created_by'],
        'invitations' => ['invited_by'],
        'leave_requests' => ['approved_by'],
        'audit_logs' => ['user_id'],
    ];

    /**
     * A-t-elle déjà travaillé, dans n'importe quelle entreprise ?
     */
    public function hasWorked(): bool
    {
        foreach (self::WORK_COLUMNS as $table => $columns) {
            $found = DB::table($table)
                ->where(fn ($q) => collect($columns)->each(fn (string $column) => $q->orWhere($column, $this->id)))
                // Modifier son propre compte n'est pas travailler
                ->when($table === 'activity_log', fn ($q) => $q
                    ->where('causer_type', $this->getMorphClass())
                    ->where(fn ($q) => $q->whereNull('subject_id')
                        ->orWhere('subject_id', '!=', $this->id)
                        ->orWhere('subject_type', '!=', $this->getMorphClass())))
                ->exists();
            if ($found) {
                return true;
            }
        }

        return false;
    }

    /**
     * $actor peut-il désactiver, réactiver ou supprimer ce compte ?
     * Jamais le sien, ni celui d'un responsable au-dessus de lui.
     */
    public function canBeManagedBy(User $actor, ?Company $company = null): bool
    {
        return ! $this->is($actor)
            && ($actor->is_super_admin || (! $this->is_super_admin && ($actor->isAdminOf($company) || ! $this->isAdminOf($company))));
    }

    public function canBeDeletedBy(User $actor, ?Company $company = null): bool
    {
        return $this->canBeManagedBy($actor, $company)
            && ! $this->worksElsewhere($company, $actor)
            && ! once(fn () => $this->hasWorked()); // demandé plusieurs fois par ligne affichée
    }

    /**
     * Appartient-elle à une autre entreprise, que $actor ne dirige pas ?
     * Un compte est unique : le fermer ici le fermerait aussi là-bas.
     */
    public function worksElsewhere(?Company $company, User $actor): bool
    {
        if (! $company || $actor->is_super_admin) {
            return false;
        }

        // Les rôles sont d'ordinaire filtrés sur l'entreprise affichée
        $ran = $actor->roles()->withoutGlobalScopes()
            ->whereIn('roles.slug', ['admin', 'administrateur', 'Administrateur'])
            ->pluck('model_has_roles.company_id');

        return $this->companies()->whereNotIn('companies.id', $ran->push($company->id))->exists();
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class);
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->companies->where('is_active', '!==', false)->values();
    }

    /** Toutes ses entreprises sont suspendues par le super admin : plus rien à ouvrir. */
    public function isSuspended(): bool
    {
        return ! $this->is_super_admin
            && $this->companies->isNotEmpty()
            && $this->companies->every(fn (Company $company) => $company->is_active === false);
    }

    public function canAccessTenant(Model $tenant): bool
    {
        if ($this->is_super_admin) {
            return true;
        }
        // Entreprise suspendue : relue dans la liste, $tenant peut dater d'avant la suspension
        return $this->companies->contains(fn (Company $company) => $company->is($tenant) && $company->is_active !== false);
    }

    /**
     * L'utilisateur fait-il partie de cette entreprise ? (le super admin a accès à toutes)
     * À vérifier hors du panneau Filament, où rien ne filtre par entreprise.
     */
    public function canAccessCompany(mixed $companyId): bool
    {
        // Entier strict : « 12abc » ne doit pas être lu 12 par MySQL après la vérification
        if (! is_int($companyId) && ! (is_string($companyId) && ctype_digit($companyId))) {
            return false;
        }

        return $this->is_super_admin
            || $this->companies()->where('companies.id', (int) $companyId)->where('companies.is_active', true)->exists();
    }

    /**
     * Vérifie si l'utilisateur est admin de l'entreprise courante
     * Utilise maintenant le système de rôles basé sur les tables
     */
    public function isAdmin(): bool
    {
        return $this->isAdminOf();
    }

    /**
     * Vérifie si l'utilisateur est manager
     */
    public function isManager(): bool
    {
        $role = $this->currentRole();
        if (!$role) return false;

        $managerSlugs = ['manager', 'gestionnaire', 'gerant', 'responsable', 'responsable-boutique', 'chef-boutique'];
        return in_array($role->slug, $managerSlugs);
    }

    /**
     * Vérifie si l'utilisateur est un simple utilisateur
     */
    public function isUser(): bool
    {
        return $this->hasRole('user') || $this->hasRole('utilisateur');
    }

    /**
     * Vérifie si l'utilisateur est caissier
     */
    public function isCashier(): bool
    {
        return $this->hasRole('cashier') || $this->hasRole('caissier') || $this->hasRole('vendeur');
    }

    /**
     * Personne qui ne fait que vendre ou encaisser : elle travaille sur l'écran de caisse
     * et ne voit ni le tableau de bord ni les pages de gestion.
     *
     * Reconnaît aussi un rôle créé par l'entreprise (« Caissier vendeur »), d'après ses droits.
     */
    public function isTillStaff(?Company $company = null): bool
    {
        if ($this->isAdminOf($company)) {
            return false;
        }
        if ($this->hasAnyRole(['cashier', 'caissier', 'vendeur'], $company)) {
            return true;
        }

        $rights = $this->rolesForCompany($company)->flatMap(fn (Role $role) => $role->permissions)->pluck('slug')->unique();

        return $rights->intersect(['pos.sell', 'pos.collect'])->isNotEmpty()
            && $rights->every(fn (string $right) => $right === 'products.view' || in_array(
                Str::before($right, '.'),
                ['pos', 'customers', 'sales', 'quotes', 'deliveries', 'tontine', 'expenses'],
                true
            ));
    }

    /**
     * Les invitations envoyées par cet utilisateur
     */
    public function sentInvitations()
    {
        return $this->hasMany(Invitation::class, 'invited_by');
    }

    /**
     * Filament: déterminer si l'utilisateur peut accéder à un panel.
     * Utilise maintenant le système de rôles basé sur les tables
     */
    public function canAccessPanel(Panel $panel): bool
    {
        // Bloquer l'accès si le compte est désactivé, ou son entreprise suspendue
        if (!$this->is_active || $this->isSuspended()) {
            return false;
        }

        if ($panel->getId() === 'superadmin') {
            return $this->is_super_admin;
        }

        if ($panel->getId() === 'admin') {
            // Les super admins ont toujours accès
            if ($this->is_super_admin) {
                return true;
            }
            // Tout utilisateur actif peut accéder au panel admin
            // (s'il n'a pas de company, il sera redirigé vers /admin/new)
            return true;
        }
        
        if ($panel->getId() === 'caisse') {
            // Admin ou caissier peuvent accéder à la caisse
            if ($this->is_super_admin) {
                return true;
            }
            return $this->isAdmin() || $this->isCashier();
        }
        
        return false;
    }

    /**
     * Récupère le nom d'affichage du rôle principal pour l'entreprise courante
     */
    public function getRoleDisplayAttribute(): string
    {
        $role = $this->currentRole();
        return $role ? $role->name : 'Aucun rôle';
    }

    /**
     * Vérifie si l'utilisateur peut gérer un module spécifique
     */
    public function canManage(string $module): bool
    {
        return $this->hasPermission("{$module}.manage") || 
               $this->hasPermission("{$module}.edit") || 
               $this->isAdmin();
    }

    /**
     * Vérifie si l'utilisateur peut voir un module spécifique
     */
    public function canView(string $module): bool
    {
        return $this->hasPermission("{$module}.view") || 
               $this->hasPermission("{$module}.manage") || 
               $this->isAdmin();
    }

    // ============================================
    // GESTION DES ENTREPÔTS / BOUTIQUES
    // ============================================

    /**
     * Les entrepôts/boutiques auxquels l'utilisateur a accès
     */
    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class, 'user_warehouse')
            ->withPivot('is_default')
            ->withTimestamps();
    }

    // ============================================
    // TONTINE — TONTINIER (agent de collecte)
    // ============================================

    /** Zones gérées par ce tontinier. */
    public function zones(): BelongsToMany
    {
        return $this->belongsToMany(\App\Models\Zone::class, 'tontinier_zone', 'user_id', 'zone_id')->withTimestamps();
    }

    public function isTontinier(): bool
    {
        return $this->hasRole('tontinier');
    }

    /**
     * Agents de collecte d'une entreprise : rôle « Tontinier », ou rôle ayant le
     * droit de collecte sans être un rôle de bureau (voir Tontine::canManage).
     */
    public function scopeTontiniersOf(Builder $query, ?int $companyId): Builder
    {
        return $query->whereHas('roles', fn ($r) => $r
            ->where('model_has_roles.company_id', $companyId)
            ->where(fn ($q) => $q
                ->where('roles.slug', 'tontinier')
                ->orWhere(fn ($q) => $q
                    ->whereNotIn('roles.slug', ['admin', 'administrateur'])
                    ->whereHas('permissions', fn ($p) => $p->where('slug', 'tontine.collect'))
                    ->whereDoesntHave('permissions', fn ($p) => $p->whereIn('slug', ['tontine.manage', 'pos.collect'])))));
    }

    /**
     * IDs des zones gérées par ce tontinier pour l'entreprise courante.
     */
    public function tontinierZoneIds(): array
    {
        $companyId = filament()->getTenant()?->id;

        return $this->zones()
            ->when($companyId, fn ($q) => $q->where('zones.company_id', $companyId))
            ->pluck('zones.id')
            ->all();
    }

    /**
     * Récupère l'entrepôt par défaut de l'utilisateur pour l'entreprise courante
     */
    public function defaultWarehouse(): ?Warehouse
    {
        $companyId = filament()->getTenant()?->id;
        
        if (!$companyId) {
            return null;
        }

        // D'abord chercher l'entrepôt marqué par défaut
        $default = $this->warehouses()
            ->where('company_id', $companyId)
            ->wherePivot('is_default', true)
            ->first();

        if ($default) {
            return $default;
        }

        // Sinon retourner le premier entrepôt assigné
        return $this->warehouses()
            ->where('company_id', $companyId)
            ->first();
    }

    /**
     * Récupère l'ID de l'entrepôt courant (pour le scope)
     * Retourne null si admin (pas de restriction)
     */
    public function currentWarehouseId(): ?int
    {
        // Les admins et super admins voient tout
        if ($this->is_super_admin || $this->isAdmin()) {
            return null;
        }

        return $this->defaultWarehouse()?->id;
    }

    /**
     * Récupère les IDs de tous les entrepôts accessibles
     * Retourne null si admin (pas de restriction)
     */
    public function accessibleWarehouseIds(): ?array
    {
        // Les admins et super admins voient tout
        if ($this->is_super_admin || $this->isAdmin()) {
            return null;
        }

        $companyId = filament()->getTenant()?->id;
        
        if (!$companyId) {
            return [];
        }

        return $this->warehouses()
            ->where('company_id', $companyId)
            ->pluck('warehouses.id')
            ->toArray();
    }

    /**
     * Vérifie si l'utilisateur a accès à un entrepôt spécifique
     */
    public function hasAccessToWarehouse(int $warehouseId): bool
    {
        // Les admins ont accès à tous les entrepôts
        if ($this->is_super_admin || $this->isAdmin()) {
            return true;
        }

        return $this->warehouses()->where('warehouses.id', $warehouseId)->exists();
    }

    /**
     * Vérifie si l'utilisateur est restreint à des entrepôts spécifiques
     * Un utilisateur non-admin est TOUJOURS restreint (même sans entrepôt assigné)
     */
    public function hasWarehouseRestriction(): bool
    {
        // Les admins et super admins n'ont pas de restriction
        if ($this->is_super_admin || $this->isAdmin()) {
            return false;
        }

        // Tous les autres utilisateurs sont restreints
        // S'ils n'ont pas d'entrepôt assigné, ils ne voient rien
        return true;
    }

    /**
     * Définit l'entrepôt par défaut pour l'utilisateur
     */
    public function setDefaultWarehouse(int $warehouseId): void
    {
        // Retirer le flag par défaut des autres entrepôts
        $this->warehouses()->updateExistingPivot(
            $this->warehouses()->pluck('warehouses.id')->toArray(),
            ['is_default' => false]
        );

        // Définir le nouveau par défaut
        if ($this->warehouses()->where('warehouses.id', $warehouseId)->exists()) {
            $this->warehouses()->updateExistingPivot($warehouseId, ['is_default' => true]);
        }
    }

    /**
     * Retourne le nom d'affichage pour l'opérateur e-MCeF
     * Format: "Nom Utilisateur - Boutique"
     */
    public function getEmcefOperatorName(): string
    {
        $warehouse = $this->defaultWarehouse();
        
        if ($warehouse) {
            return "{$this->name} - {$warehouse->name}";
        }

        return $this->name;
    }
}
