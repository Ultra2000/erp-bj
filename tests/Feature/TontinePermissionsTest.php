<?php

use App\Filament\Pages\CollecteParZone;
use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\SaverResource\Pages\ListSavers;
use App\Filament\Resources\ZoneResource\Pages\EditZone;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Zone;
use App\Support\Tontine;
use Filament\Facades\Filament;
use Livewire\Livewire;

/* Les droits « Tontine » se donnent depuis Administration > Rôles, et la collecte reste limitée aux zones de l'agent. */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $this->admin = User::factory()->create(['name' => 'Patron Test']);
    $this->company->users()->attach($this->admin->id);
    $adminRole = Role::withoutGlobalScopes()->where('company_id', $this->company->id)->where('slug', 'admin')->sole();
    $this->admin->roles()->attach($adminRole->id, ['company_id' => $this->company->id]);
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->manage = Permission::where('slug', 'tontine.manage')->sole();
    $this->collect = Permission::where('slug', 'tontine.collect')->sole();

    $this->makeUser = function (string $name, array $slugs) {
        $role = Role::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => $name, 'slug' => Str::slug($name)]);
        $role->permissions()->sync(Permission::whereIn('slug', $slugs)->pluck('id'));
        $user = User::factory()->create(['name' => "{$name} Test"]);
        $this->company->users()->attach($user->id);
        $user->roles()->attach($role->id, ['company_id' => $this->company->id]);

        return $user;
    };

    [$this->north, $this->south] = collect(['Nord', 'Sud'])->map(fn ($n) => Zone::create(['company_id' => $this->company->id, 'name' => $n, 'is_active' => true]))->all();
    [$this->awa, $this->koffi] = collect([['Awa Nord', $this->north], ['Koffi Sud', $this->south]])->map(function ($c) {
        $customer = Customer::create(['company_id' => $this->company->id, 'name' => $c[0], 'phone' => '0100000000', 'zone_id' => $c[1]->id]);
        $customer->deposit(5000);

        return $customer->fresh();
    })->all();
});

it('crée les droits manquants sans toucher aux attributions', function () {
    $roles = fn () => Permission::where('module', 'tontine')->with('roles')->get()->mapWithKeys(fn ($p) => [$p->slug => $p->roles->pluck('slug')->all()])->sortKeys()->all();
    $before = $roles();
    (require database_path('migrations/2026_12_24_000002_add_tontine_permissions.php'))->up();

    expect($before)->toBe(['tontine.collect' => ['admin'], 'tontine.manage' => ['admin']])->and($roles())->toBe($before);
});

it('affiche les droits dans la page du rôle et garde les autres', function () {
    $user = ($this->makeUser)('Assistant', ['products.view', 'sales.view']);
    $role = $user->roles()->first();

    Livewire::test(EditRole::class, ['record' => $role->id])
        ->assertSee('Tontine & Épargne')->assertSee('Gérer la tontine')->assertSee('Collecter la tontine')
        ->fillForm(['perm_tontine' => [$this->manage->id]])
        ->call('save')->assertHasNoFormErrors();

    expect($role->permissions()->pluck('slug')->sort()->values()->all())->toBe(['products.view', 'sales.view', 'tontine.manage'])
        ->and(Tontine::canManage(User::find($user->id)))->toBeTrue()
        ->and(Tontine::visibleZoneIds(User::find($user->id)))->toBeNull();
});

it('crée un rôle avec le droit de collecte', function () {
    Livewire::test(CreateRole::class)
        ->fillForm(['name' => 'Agent terrain', 'slug' => 'agent-terrain', 'perm_tontine' => [$this->collect->id]])
        ->call('create')->assertHasNoFormErrors();

    expect(Role::where('slug', 'agent-terrain')->sole()->permissions()->pluck('slug')->all())->toBe(['tontine.collect']);
});

it('limite un rôle personnalisé de collecte à ses zones', function () {
    $agent = ($this->makeUser)('Agent terrain', ['tontine.collect']);
    $this->actingAs($agent);

    // Aucune zone affectée : aucun épargnant
    Livewire::test(ListSavers::class)->assertCanNotSeeTableRecords([$this->awa, $this->koffi]);

    $agent->zones()->attach($this->north->id);
    Livewire::test(ListSavers::class)
        ->assertCanSeeTableRecords([$this->awa])->assertCanNotSeeTableRecords([$this->koffi])
        ->callTableAction('depot', $this->awa, ['amount' => 1000, 'payment_method' => 'cash'])
        ->assertHasNoTableActionErrors();

    expect((int) $this->awa->fresh()->savings_balance)->toBe(6000)->and(Tontine::canManage($agent))->toBeFalse();
});

it('propose les agents de collecte, et eux seuls, dans les zones', function () {
    $agent = ($this->makeUser)('Agent terrain', ['tontine.collect']);
    $tontinier = ($this->makeUser)('Tontinier', ['tontine.collect']);
    ($this->makeUser)('Bureau', ['tontine.collect', 'tontine.manage']);
    ($this->makeUser)('Magasin', ['products.view']);

    $ids = User::tontiniersOf($this->company->id)->pluck('id')->sort()->values()->all();
    expect($ids)->toBe([$agent->id, $tontinier->id])
        ->and(collect(CollecteParZone::buildData($this->company->id)['agentRows'])->pluck('name')->all())->toBe(['Agent terrain Test', 'Tontinier Test']);

    Livewire::test(EditZone::class, ['record' => $this->north->id])
        ->assertSee('Agent terrain Test')->assertDontSee('Bureau Test')->assertDontSee('Magasin Test')
        ->fillForm(['tontiniers' => [$agent->id]])->call('save')->assertHasNoFormErrors();
    expect($agent->zones()->pluck('zones.id')->all())->toBe([$this->north->id]);
});

it('laisse un caissier voir tous les épargnants, comme avant', function () {
    $cashier = ($this->makeUser)('Encaisseur', ['pos.access', 'pos.collect']);
    $this->actingAs($cashier);

    Livewire::test(ListSavers::class)->assertCanSeeTableRecords([$this->awa, $this->koffi]);
});
