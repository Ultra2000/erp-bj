<?php

use App\Filament\Resources\WarehouseResource\Pages\EditWarehouse;
use App\Filament\Resources\WarehouseResource\Pages\ViewWarehouse;
use App\Filament\Resources\WarehouseResource\RelationManagers\ProductsRelationManager;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $admin = User::factory()->create();
    $admin->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->attach($admin->id);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->shop = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
    $this->depot = Warehouse::create(['company_id' => $this->company->id, 'code' => 'DEP', 'name' => 'Dépôt', 'type' => 'warehouse', 'is_active' => true]);
    $this->rice = Product::create(['company_id' => $this->company->id, 'name' => 'Riz', 'price' => 4000, 'stock' => 10, 'unit' => 'sac']);

    $this->tab = fn (Warehouse $warehouse, string $page = EditWarehouse::class) => Livewire::test(
        ProductsRelationManager::class,
        ['ownerRecord' => $warehouse, 'pageClass' => $page],
    );
    $this->loginWith = function (array $rights): void {
        $user = User::factory()->create();
        $this->company->users()->attach($user->id);
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Essai', 'slug' => 'essai']);
        foreach ($rights as $right) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $right], ['name' => $right, 'module' => 'products', 'action' => 'x'])->id);
        }
        $user->roles()->attach($role->id, ['company_id' => $this->company->id]);
        $user->warehouses()->attach($this->shop->id);
        $this->actingAs($user->fresh());
    };
});

it('réserve les quantités de la fiche entrepôt à ceux qui gèrent le stock ou les produits', function (array $rights, bool $allowed) {
    ($this->loginWith)(['products.view', 'warehouses.view', ...$rights]);

    $tab = ($this->tab)($this->shop, ViewWarehouse::class)->assertCanSeeTableRecords([$this->rice]);
    if ($allowed) {
        $tab->assertTableActionVisible('attach')->assertTableActionVisible('adjustStock')
            ->callTableAction('quickAdjust', $this->rice, ['quantity' => -3, 'reason' => 'Casse'])
            ->assertHasNoTableActionErrors()->assertNotified('Stock ajusté');
    } else {
        $tab->assertTableActionHidden('attach')->assertTableActionHidden('adjustStock')->assertTableActionHidden('quickAdjust', $this->rice);
    }

    expect($this->shop->getProductStock($this->rice->id))->toBe($allowed ? 7.0 : 10.0);
})->with([
    'lecture seule' => [[], false],
    'gérer le stock' => [['products.stock'], true],
    'modifier les produits' => [['products.edit'], true],
]);

it('ajoute un produit à l’entrepôt une seule fois, avec ses seuils et une trace', function () {
    ($this->tab)($this->depot)->callTableAction('attach', data: ['product_id' => $this->rice->id, 'quantity' => 7, 'min_quantity' => 2])
        ->assertHasNoTableActionErrors()->assertNotified('Produit ajouté')->assertCanSeeTableRecords([$this->rice]);
    ($this->tab)($this->depot)->callTableAction('attach', data: ['product_id' => $this->rice->id, 'quantity' => 5])
        ->assertHasTableActionErrors(['product_id']);

    $row = DB::table('product_warehouse')->where('warehouse_id', $this->depot->id)->sole();
    expect([(float) $row->quantity, (float) $row->min_quantity, $row->company_id])->toBe([7.0, 2.0, $this->company->id])
        ->and(StockMovement::where('warehouse_id', $this->depot->id)->get()->map(fn ($m) => [$m->type, (int) $m->quantity])->all())->toBe([['initial', 7]])
        ->and($this->shop->getProductStock($this->rice->id))->toBe(10.0);
});

it('range un produit dans l’emplacement choisi et ajuste le bon', function () {
    $shelf = WarehouseLocation::create(['company_id' => $this->company->id, 'warehouse_id' => $this->shop->id, 'code' => 'A1', 'name' => 'Rayon A1', 'type' => 'shelf', 'is_active' => true]);

    ($this->tab)($this->shop)->callTableAction('attach', data: ['product_id' => $this->rice->id, 'location_id' => $shelf->id, 'quantity' => 4])
        ->assertHasNoTableActionErrors();

    expect($this->shop->getProductStock($this->rice->id, $shelf->id))->toBe(4.0)
        ->and($this->shop->getProductStock($this->rice->id, null))->toBe(10.0);

    // Rangé à deux endroits : « Ajuster » demande lequel et ne change que celui-là
    ($this->tab)($this->shop)->callTableAction('quickAdjust', $this->rice, ['quantity' => -1, 'reason' => 'Casse'])
        ->assertHasTableActionErrors(['location_id']);
    ($this->tab)($this->shop)->callTableAction('quickAdjust', $this->rice, ['location_id' => $shelf->id, 'quantity' => -1, 'reason' => 'Casse'])
        ->assertHasNoTableActionErrors();
    ($this->tab)($this->shop)->callTableAction('quickAdjust', $this->rice, ['location_id' => 0, 'quantity' => 2, 'reason' => 'Retrouvés'])
        ->assertHasNoTableActionErrors();

    expect($this->shop->getProductStock($this->rice->id, $shelf->id))->toBe(3.0)
        ->and($this->shop->getProductStock($this->rice->id, null))->toBe(12.0);
});

it('refuse une quantité initiale négative et ne propose plus d’effacer un stock', function () {
    ($this->tab)($this->depot)->callTableAction('attach', data: ['product_id' => $this->rice->id, 'quantity' => -5])
        ->assertHasTableActionErrors(['quantity']);
    ($this->tab)($this->shop)->assertTableActionDoesNotExist('detach')->assertTableBulkActionDoesNotExist('detach');

    expect($this->depot->getProductStock($this->rice->id))->toBe(0.0);
});
