<?php

use App\Models\Customer;
use App\Filament\Resources\CustomerResource\Pages\ListCustomers;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Les comptes : désactiver, réactiver, ne pas effacer l'historique, et ouvrir le bon écran.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $this->warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->first()
        ?? Warehouse::create(['company_id' => $this->company->id, 'code' => 'BTQ', 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);

    // $role : le slug d'un rôle livré avec l'entreprise, ou les droits d'un rôle qu'elle a créé
    $this->person = function (string|array $role, array $attributes = [], ?Company $company = null): User {
        $company ??= $this->company;
        if (is_array($role)) {
            $made = Role::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Rôle', 'slug' => 'role-' . Str::random(6)]);
            foreach ($role as $slug) {
                $made->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => Str::before($slug, '.'), 'action' => 'view'])->id);
            }
        } else {
            $made = Role::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'slug' => $role], ['name' => ucfirst($role)]);
        }
        $user = User::factory()->create($attributes);
        $company->users()->attach($user->id);
        $user->roles()->attach($made->id, ['company_id' => $company->id]);
        if ($company->is($this->company)) {
            $user->warehouses()->attach($this->warehouse->id);
        }

        return $user->fresh();
    };
    $this->openTill = fn (User $user) => CashSession::openSession($this->company->id, $user->id, 20000);

    $this->as = function (User $user) {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        return $this;
    };
    $this->login = function (User $user) {
        $this->app['auth']->forgetGuards();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant(null);

        return Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])->call('authenticate');
    };

    $this->admin = ($this->person)('admin');
    $this->cashier = ($this->person)('cashier');
});

// ── 1. Désactiver, réactiver ───────────────────

it('désactive puis réactive un compte sans toucher à son historique', function () {
    ($this->openTill)($this->cashier);
    ($this->as)($this->admin);

    Livewire::test(ListUsers::class)->callTableAction('toggle_account', $this->cashier)->assertNotified('Compte désactivé');
    expect($this->cashier->fresh()->is_active)->toBeFalse()
        ->and($this->cashier->roles()->count())->toBe(1)
        ->and(CashSession::withoutGlobalScopes()->count())->toBe(1);

    Livewire::test(ListUsers::class)->callTableAction('toggle_account', $this->cashier->fresh())->assertNotified('Compte réactivé');
    expect($this->cashier->fresh()->is_active)->toBeTrue();
});

it('prévient quand la caisse de la personne est encore ouverte', function () {
    ($this->openTill)($this->cashier);
    ($this->as)($this->admin);

    Livewire::test(ListUsers::class)->mountTableAction('toggle_account', $this->cashier)->assertSee('sa caisse est encore ouverte');
});

it('refuse de désactiver son propre compte ou un responsable au-dessus de soi', function () {
    $manager = ($this->person)(['users.manage']);

    ($this->as)($this->admin);
    Livewire::test(ListUsers::class)->assertTableActionHidden('toggle_account', $this->admin);

    ($this->as)($manager);
    Livewire::test(ListUsers::class)
        ->assertTableActionHidden('toggle_account', $this->admin)
        ->assertTableActionVisible('toggle_account', $this->cashier);
});

it('ne ferme pas un compte qui sert aussi dans une entreprise que je ne dirige pas', function () {
    $other = Company::create(['name' => 'Voisine', 'slug' => 'voisine', 'currency' => 'XOF', 'is_active' => true]);
    $other->users()->attach($this->cashier->id);
    ($this->as)($this->admin);

    Livewire::test(ListUsers::class)->callTableAction('toggle_account', $this->cashier)->assertNotified('Compte partagé avec une autre entreprise');
    expect($this->cashier->fresh()->is_active)->toBeTrue();

    // Celui qui dirige les deux entreprises peut le faire
    $other->users()->attach($this->admin->id);
    $this->admin->roles()->attach(Role::withoutGlobalScopes()->where('company_id', $other->id)->where('slug', 'admin')->first()->id, ['company_id' => $other->id]);
    ($this->as)($this->admin->fresh());
    Livewire::test(ListUsers::class)->callTableAction('toggle_account', $this->cashier)->assertNotified('Compte désactivé');
});

it('refuse la connexion à un compte désactivé et dit pourquoi', function () {
    $this->cashier->update(['is_active' => false]);

    ($this->login)($this->cashier)->assertHasErrors(['data.email' => ['Ce compte est désactivé. Adressez-vous à votre responsable.']]);
    $this->assertGuest();

    // Sans le bon mot de passe, rien n'est dit de l'état du compte
    Livewire::test(Login::class)->fillForm(['email' => $this->cashier->email, 'password' => 'autre-chose'])->call('authenticate')
        ->assertHasErrors(['data.email'])->assertDontSee('désactivé');

    $this->post('/login', ['email' => $this->cashier->email, 'password' => 'password']);
    $this->assertGuest();
});

it('arrête une caisse déjà ouverte dès que le compte est désactivé', function () {
    ($this->as)($this->cashier);
    $headers = ['X-Company-Id' => $this->company->id];
    $this->getJson('/api/pos/session/check', $headers)->assertOk();

    User::whereKey($this->cashier->id)->update(['is_active' => false]);
    ($this->as)($this->cashier->fresh());

    $this->postJson('/api/pos/sale', [], $headers)->assertStatus(401)->assertJson(['success' => false]);
    $this->assertGuest();

    ($this->as)($this->cashier->fresh());
    $this->get('/admin/boutique-test/cash-register-page')->assertRedirect('/admin/login');
});

it('applique les mêmes règles depuis la fiche employé', function () {
    $employee = fn (User $user) => Employee::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'employee_number' => 'E' . $user->id, 'first_name' => 'Awa', 'last_name' => 'Test', 'position' => 'Vente', 'hire_date' => now(), 'status' => 'active']);
    $mine = $employee($this->admin);
    $theirs = $employee($this->cashier);
    ($this->as)($this->admin);

    Livewire::test(ListEmployees::class)
        ->assertTableActionHidden('deactivate_account', $mine)
        ->callTableAction('deactivate_account', $theirs);
    expect($this->cashier->fresh()->is_active)->toBeFalse();
});

// ── 2. Suppression ─────────────────────────────

it('ne supprime jamais un compte qui a tenu une caisse', function () {
    ($this->openTill)($this->cashier);
    ($this->as)($this->admin);

    Livewire::test(ListUsers::class)->assertTableActionHidden('delete', $this->cashier);
    Livewire::test(EditUser::class, ['record' => $this->cashier->id])->assertActionHidden('delete');
    expect($this->cashier->delete())->toBeFalse()
        ->and(User::find($this->cashier->id))->not->toBeNull()
        ->and(CashSession::withoutGlobalScopes()->count())->toBe(1);
});

it('supprime encore un compte créé par erreur', function () {
    ($this->as)($this->admin);

    Livewire::test(ListUsers::class)->callTableAction('delete', $this->cashier);
    expect(User::find($this->cashier->id))->toBeNull();
});

it('garde les comptes qui ont servi dans une suppression groupée', function () {
    ($this->openTill)($this->cashier);
    $unused = ($this->person)('cashier');
    ($this->as)($this->admin);

    Livewire::test(ListUsers::class)
        ->callTableBulkAction('delete', [$this->cashier, $unused, $this->admin])
        ->assertNotified('1 compte(s) supprimé(s)');
    expect(User::whereKey([$this->cashier->id, $unused->id, $this->admin->id])->pluck('id')->all())
        ->toEqualCanonicalizing([$this->cashier->id, $this->admin->id]);
});

it('ne laisse pas un caissier effacer ses caisses depuis son profil', function () {
    ($this->openTill)($this->cashier);
    ($this->as)($this->cashier);

    $this->delete('/profile', ['password' => 'password'])->assertSessionHasErrorsIn('userDeletion', 'password');
    $this->assertAuthenticated();
    expect(CashSession::withoutGlobalScopes()->count())->toBe(1);
});

it('trouve toutes les colonnes où une personne laisse une trace', function () {
    foreach ((new ReflectionClassConstant(User::class, 'WORK_COLUMNS'))->getValue() as $table => $columns) {
        expect(Schema::hasColumns($table, $columns))->toBeTrue($table);
    }
    expect($this->cashier->hasWorked())->toBeFalse();
});

// ── 3. Écran ouvert à la connexion ─────────────

it('ouvre à chacun son écran après la connexion', function (string|array $role, string $screen) {
    $user = ($this->person)($role);
    if ($role === 'tontinier') { // rôle créé à la main dans chaque entreprise
        $user->roles->first()->permissions()->attach(Permission::firstOrCreate(['slug' => 'tontine.collect'], ['name' => 'Collecter', 'module' => 'tontine', 'action' => 'collect'])->id);
    }

    ($this->login)($user)->assertRedirect(url('/admin/boutique-test'));
    ($this->as)($user);
    $this->get('/admin/boutique-test')->assertRedirect(url('/admin/boutique-test/' . $screen));
    $this->get('/admin/boutique-test/' . $screen)->assertOk();
})->with([
    'caissier' => ['cashier', 'cash-register-page'],
    'vendeur' => ['vendeur', 'cash-register-page'],
    'rôle créé par l’entreprise' => [['pos.access', 'pos.sell', 'pos.collect', 'customers.create'], 'cash-register-page'],
    'tontinier' => ['tontinier', 'savers'],
    'magasinier' => ['magasinier', 'dashboard'],
    'administrateur' => ['admin', 'dashboard'],
]);

it('laisse le guide accessible au caissier', function () {
    ($this->as)($this->cashier);

    $this->get('/admin/boutique-test/guide')->assertOk();
});

it('rouvre la page demandée avant la connexion', function () {
    session(['url.intended' => url('/admin/boutique-test/guide')]);

    ($this->login)($this->cashier)->assertRedirect(url('/admin/boutique-test/guide'));
});

it('garde le tableau de bord à un rôle qui vend et gère le stock', function () {
    $user = ($this->person)(['pos.sell', 'products.view', 'products.update', 'purchases.view']);

    expect($user->isTillStaff($this->company))->toBeFalse();
});

// ── Droits sur les clients ───────────────────

it('laisse modifier un client à qui la page Rôles en donne le droit', function (array $rights, bool $allowed) {
    $customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam']);
    ($this->as)(($this->person)($rights));

    $list = Livewire::test(ListCustomers::class);
    $page = Livewire::test(EditCustomer::class, ['record' => $customer->id]);
    if (! $allowed) {
        $list->assertTableActionHidden('edit', $customer)->assertTableBulkActionHidden('assignZone');
        $page->assertForbidden();

        return;
    }
    $list->assertTableActionVisible('edit', $customer)->assertTableActionHidden('delete', $customer)->assertTableBulkActionVisible('assignZone');
    $page->fillForm(['name' => 'Mariam Kora', 'phone' => '0197000000', 'address' => 'Cotonou'])->call('save')->assertHasNoFormErrors();
    expect($customer->fresh()->name)->toBe('Mariam Kora');
})->with([
    'modifier' => [['customers.view', 'customers.edit'], true],
    'voir seulement' => [['customers.view'], false],
    'voir et créer' => [['customers.view', 'customers.create'], false],
]);
