<?php

use App\Filament\Pages\AccountingReports;
use App\Filament\Pages\CreancesClients;
use App\Filament\Pages\ReportsCenter;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\CustomerResource\RelationManagers\SavingsRelationManager;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\SaverResource\Pages\ListSavers;
use App\Filament\Resources\SavingsTransactionResource\Pages\ListSavingsTransactions;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Zone;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/* Dans une même entreprise, chaque rapport s'ouvre selon le rôle : voir App\Support\Reports. */
beforeEach(function () {
    config(['dompdf.options.enable_remote' => false]);

    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $this->company->update(['settings' => ['modules' => ['accounting' => true, 'sales' => true, 'pos' => true, 'purchases' => true, 'stock' => true]]]);

    $this->userWith = function (array $slugs, ?string $roleSlug = null, ?Company $company = null): User {
        $company ??= $this->company;
        $roleSlug ??= 'role-' . uniqid();
        $role = Role::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'slug' => $roleSlug], ['name' => ucfirst($roleSlug)]);
        $role->permissions()->sync(Permission::whereIn('slug', $slugs)->pluck('id'));
        expect($role->permissions()->count())->toBe(count($slugs));
        $user = User::factory()->create();
        $company->users()->attach($user->id);
        $user->roles()->attach($role->id, ['company_id' => $company->id]);

        return $user;
    };

    [$north, $south] = collect(['Nord', 'Sud'])->map(fn ($n) => Zone::create(['company_id' => $this->company->id, 'name' => $n, 'is_active' => true]))->all();
    [$this->awa, $this->koffi, $this->noZone] = collect([['Awa', $north->id], ['Koffi', $south->id], ['Sans zone', null]])
        ->map(fn ($c) => tap(Customer::create(['company_id' => $this->company->id, 'name' => $c[0], 'phone' => '0100000000', 'zone_id' => $c[1]]))->deposit(5000))->all();
    $this->agent = ($this->userWith)(['tontine.collect']);
    $this->agent->zones()->attach($north->id);

    // Familles ouvertes à cet utilisateur, hors panneau Filament comme dans un vrai navigateur
    $this->opened = function (User $user): array {
        $result = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = $route->getName();
            $family = collect($route->gatherMiddleware())->map(fn ($m) => is_string($m) && str_contains($m, 'EnsureCompanyAccess:') ? str($m)->after(':')->toString() : null)->filter()->first();
            if (! $family || $name === 'reports.stock-movements') { // vue inexistante
                continue;
            }
            Filament::setTenant(null);
            $status = $this->actingAs($user->fresh())->get(route($name, [$route->parameterNames()[0] ?? 'company' => $this->company->id]))->baseResponse->getStatusCode();
            expect($status)->toBeIn([200, 403], $name);
            $result[$family][] = $status;
        }

        // Une famille s'ouvre ou se refuse en entier
        return collect($result)->each(fn ($s, $f) => expect(array_unique($s))->toHaveCount(1, $f))->filter(fn ($s) => $s[0] === 200)->keys()->sort()->values()->all();
    };
    $this->statement = function (User $user, Customer $customer): int {
        Filament::setTenant(null);

        return $this->actingAs($user->fresh())->get(route('tontine.statement', $customer->id))->baseResponse->getStatusCode();
    };
    $this->inPanel = function (User $user) {
        $this->actingAs($user->fresh());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    };
});

it('rattache chaque rapport à une famille de droits', function () {
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'reports/') && $route->getName() !== 'tontine.statement') {
            expect(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_contains($m, 'EnsureCompanyAccess:')))->toBeTrue($route->getName());
        }
    }
});

it('ouvre les rapports selon le rôle', function (array $permissions, ?string $role, array $expected) {
    expect(($this->opened)(($this->userWith)($permissions, $role)))->toBe($expected);
})->with([
    'administrateur' => [[], 'admin', ['depenses', 'finance', 'stock', 'tontine']],
    'voir les rapports' => [['reports.view'], null, ['finance', 'stock']],
    'voir les produits' => [['products.view'], null, ['stock']],
    'voir les dépenses' => [['expenses.view'], null, ['depenses']],
    'gérer la tontine' => [['tontine.manage'], null, ['tontine']],
    'caissier' => [['pos.collect'], 'cashier', ['tontine']],
    'tontinier' => [['tontine.collect'], 'tontinier', []],
    'aucun droit' => [[], null, []],
]);

it('juge le rôle dans l’entreprise demandée', function () {
    $other = Company::create(['name' => 'Autre', 'slug' => 'autre', 'currency' => 'XOF', 'is_active' => true]);
    $user = ($this->userWith)([], 'admin', $other);
    $this->company->users()->attach($user->id);

    expect(($this->opened)($user))->toBe([])
        ->and($this->get(route('reports.financial', $other->id))->baseResponse->getStatusCode())->toBe(200)
        ->and($this->get(route('reports.financial', $other->id) . "?company_id={$this->company->id}")->baseResponse->getStatusCode())->toBe(403);
});

it('n’ouvre à l’agent que les relevés de ses zones', function () {
    expect(($this->statement)($this->agent, $this->awa))->toBe(200)
        ->and(($this->statement)($this->agent, $this->koffi))->toBe(403)
        ->and(($this->statement)($this->agent, $this->noZone))->toBe(403)
        ->and(($this->statement)(($this->userWith)(['reports.view']), $this->awa))->toBe(403)
        ->and(($this->statement)(($this->userWith)(['pos.collect']), $this->koffi))->toBe(200);
});

it('ne montre que les cartes et les boutons autorisés', function () {
    ($this->inPanel)(($this->userWith)(['products.view', 'sales.view', 'customers.view']));
    expect(ReportsCenter::canAccess())->toBeTrue()->and(AccountingReports::canAccess())->toBeFalse();
    Livewire::test(ReportsCenter::class)->assertSee('État des Stocks')->assertDontSee('Rentabilité des Ventes')->assertDontSee('Rapport TVA')->assertDontSee('/reports/financial');
    Livewire::test(CreancesClients::class)->assertActionHidden('exportPdf')->assertActionHidden('exportExcel');
    Livewire::test(SavingsRelationManager::class, ['ownerRecord' => $this->awa, 'pageClass' => EditCustomer::class])->assertTableActionHidden('statement');

    ($this->inPanel)(($this->userWith)(['reports.view', 'sales.view']));
    expect(AccountingReports::canAccess())->toBeTrue();
    Livewire::test(ReportsCenter::class)->assertSee('État des Stocks')->assertSee('Rentabilité des Ventes')->assertSee('Rapport TVA');
    Livewire::test(CreancesClients::class)->assertActionVisible('exportPdf')->assertActionVisible('exportExcel');
    Livewire::test(ListSavers::class)->assertTableActionHidden('statement', $this->awa);

    ($this->inPanel)(($this->userWith)(['expenses.view']));
    expect(ReportsCenter::canAccess())->toBeFalse();

    ($this->inPanel)($this->agent);
    Livewire::test(ListSavingsTransactions::class)->assertActionHidden('exportPdf');
    Livewire::test(ListSavers::class)->assertTableActionVisible('statement', $this->awa);

    ($this->inPanel)(($this->userWith)(['tontine.manage', 'customers.view']));
    Livewire::test(ListSavingsTransactions::class)->assertActionVisible('exportPdf');
    Livewire::test(SavingsRelationManager::class, ['ownerRecord' => $this->awa, 'pageClass' => EditCustomer::class])->assertTableActionVisible('statement');
});

it('permet de cocher « Voir les rapports » dans la page Rôles', function () {
    // Comme en production : le droit était rangé dans un module non affiché
    $view = Permission::where('slug', 'reports.view')->sole();
    $view->update(['module' => 'admin']);
    $holders = $view->roles()->withoutGlobalScopes()->pluck('roles.id')->all();
    (require database_path('migrations/2026_12_24_000003_show_reports_permission_in_roles.php'))->up();
    expect($view->fresh()->module)->toBe('reports')->and($view->roles()->withoutGlobalScopes()->pluck('roles.id')->all())->toBe($holders);

    ($this->inPanel)(($this->userWith)([], 'admin'));
    $role = Role::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Assistant', 'slug' => 'assistant']);
    Livewire::test(EditRole::class, ['record' => $role->id])->assertSee('Voir les rapports')
        ->fillForm(['perm_reports' => [$view->id]])->call('save')->assertHasNoFormErrors();
    expect($role->permissions()->pluck('slug')->all())->toBe(['reports.view']);
});
