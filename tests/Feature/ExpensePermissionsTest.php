<?php

use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Expenses;
use Filament\Facades\Filament;
use Livewire\Livewire;

/* Les droits « Dépenses » existent et se donnent depuis Administration > Rôles. */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $admin = User::factory()->create();
    $admin->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->attach($admin->id);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->role = Role::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Assistant', 'slug' => 'assistant']);
    $this->others = Permission::whereIn('slug', ['products.view', 'sales.view', 'customers.view'])->pluck('id');
    $this->role->permissions()->sync($this->others);
    $this->view = Permission::where('slug', 'expenses.view')->sole();
    $this->manage = Permission::where('slug', 'expenses.manage')->sole();
});

it('crée les deux droits une seule fois, sans les attribuer à d’autres rôles', function () {
    // Seul l'Administrateur les a : une nouvelle entreprise lui donne tous les droits
    $before = $this->view->roles()->pluck('slug')->all();
    (require database_path('migrations/2026_12_24_000001_add_expenses_permissions.php'))->up();

    expect(Permission::where('module', 'expenses')->pluck('slug')->sort()->values()->all())->toBe(['expenses.manage', 'expenses.view'])
        ->and($before)->toBe(['admin'])
        ->and($this->view->roles()->pluck('slug')->all())->toBe($before);
});

it('les affiche dans la page du rôle et garde les autres droits', function () {
    Livewire::test(EditRole::class, ['record' => $this->role->id])
        ->assertSee('Voir les dépenses')->assertSee('Gérer les dépenses')
        ->fillForm(['perm_expenses' => [$this->view->id]])
        ->call('save')->assertHasNoFormErrors();

    expect($this->role->permissions()->pluck('permissions.id')->sort()->values()->all())
        ->toBe($this->others->push($this->view->id)->sort()->values()->all());
});

it('ouvre la consultation, puis la gestion', function () {
    $user = User::factory()->create();
    $this->company->users()->attach($user->id);
    $user->roles()->attach($this->role->id, ['company_id' => $this->company->id]);
    $can = fn () => [Expenses::canView(User::find($user->id)), Expenses::canManage(User::find($user->id))];

    expect($can())->toBe([false, false]);
    $this->role->permissions()->attach($this->view->id);
    expect($can())->toBe([true, false]);
    $this->role->permissions()->attach($this->manage->id);
    expect($can())->toBe([true, true]);
});

it('compte dans le PDF les dépenses du dernier jour de la période', function () {
    $category = App\Models\ExpenseCategory::create(['company_id' => $this->company->id, 'name' => 'Transport', 'is_active' => true]);
    foreach (['2026-12-01' => 1000, '2026-12-24' => 5000, '2026-12-25' => 9000] as $day => $amount) {
        App\Models\Expense::create(['company_id' => $this->company->id, 'expense_category_id' => $category->id, 'amount' => $amount, 'payment_method' => 'cash', 'spent_at' => $day]);
    }
    $data = null;
    Illuminate\Support\Facades\View::composer('reports.expenses', function ($view) use (&$data) { $data = $view->getData(); });

    $this->get(route('reports.expenses', ['company' => $this->company->id, 'from' => '2026-12-01', 'until' => '2026-12-24']))->assertOk();

    expect($data['total'])->toBe(6000)->and($data['count'])->toBe(2);
});
