<?php

use App\Filament\Resources\InventoryResource\Pages\CountInventory;
use App\Filament\Resources\InventoryResource\Pages\ListInventories;
use App\Filament\Resources\InventoryResource\Pages\ViewInventory;
use App\Filament\Resources\InventoryResource\RelationManagers\ItemsRelationManager;
use App\Models\Company;
use App\Models\Inventory;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Filament\Facades\Filament;
use Livewire\Livewire;

/* Inventaire : 20 sacs de riz à 12 000 F, 20 cartons d'huile à 18 000 F, 8 cartons de lait à 15 000 F. */
beforeEach(function () {
    $this->makeShop = function (string $name): array {
        $company = Company::create(['name' => $name, 'slug' => str($name)->slug(), 'currency' => 'XOF', 'is_active' => true]);
        $warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Grossiste', 'email' => str($name)->slug() . '@example.test']);
        foreach (['Riz' => [12000, 20], 'Huile' => [18000, 20], 'Lait' => [15000, 8]] as $product => [$cost, $quantity]) {
            $model = Product::create(['company_id' => $company->id, 'name' => $product, 'supplier_id' => $supplier->id, 'purchase_price' => $cost, 'purchase_price_ht' => $cost, 'price' => $cost, 'sale_price_ht' => $cost, 'stock' => 0, 'min_stock' => 1, 'unit' => 'carton', 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'prices_include_vat' => false]);
            $warehouse->adjustStock($model->id, $quantity, 'initial', 'Départ');
        }
        $inventory = Inventory::withoutGlobalScopes()->create(['company_id' => $company->id, 'warehouse_id' => $warehouse->id, 'reference' => 'INV-1', 'name' => 'Décembre', 'type' => 'full', 'status' => 'draft', 'inventory_date' => now()]);
        $inventory->initializeItems();

        return [$company, $warehouse, $inventory];
    };
    [$this->company, $this->warehouse, $this->inventory] = ($this->makeShop)('Boutique Awa');

    $this->loginWith = function (array $slugs): User {
        $role = Role::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Rôle', 'slug' => 'role-' . uniqid()]);
        foreach ($slugs as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => 'inventory', 'action' => str($slug)->after('.')])->id);
        }
        $user = User::factory()->create();
        $this->company->users()->attach($user->id);
        $user->roles()->attach($role->id, ['company_id' => $this->company->id]);
        $user->warehouses()->attach($this->warehouse->id);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        return $user;
    };
    $this->item = fn (string $name, ?Inventory $inventory = null) => ($inventory ?? $this->inventory)->items()->whereHas('product', fn ($q) => $q->withoutGlobalScopes()->where('name', $name))->first();
    $this->page = fn () => Livewire::test(CountInventory::class, ['record' => $this->inventory->id]);
    $this->stock = fn (string $name) => (float) $this->warehouse->getProductStock(($this->item)($name)->product_id);
});

it('déroule un inventaire complet et corrige le stock seulement à la validation', function () {
    ($this->loginWith)(['inventory.view', 'inventory.manage']);
    Livewire::test(ViewInventory::class, ['record' => $this->inventory->id])->callAction('start')->assertHasNoActionErrors();
    foreach (['Riz' => 20, 'Huile' => 17, 'Lait' => 8] as $name => $quantity) {
        $id = ($this->item)($name)->id;
        ($this->page)()->set("counts.{$id}", $quantity)->call('countItem', $id);
    }
    ($this->page)()->call('submitForValidation');
    expect((float) $this->inventory->fresh()->value_difference)->toBe(-54000.0)->and(($this->stock)('Huile'))->toBe(20.0);

    Livewire::test(ViewInventory::class, ['record' => $this->inventory->id])->mountAction('validate')->assertDontSee('non compté(s)')->callMountedAction();
    expect($this->inventory->fresh()->status)->toBe('validated')
        ->and(($this->stock)('Huile'))->toBe(17.0)
        ->and(($this->stock)('Riz'))->toBe(20.0);
});

it('refuse une case vide, mais accepte un zéro tapé', function () {
    ($this->loginWith)(['inventory.manage']);
    $this->inventory->start();
    $id = ($this->item)('Huile')->id;

    foreach ([null, '', 'abc', '-2'] as $wrong) {
        ($this->page)()->set("counts.{$id}", $wrong)->call('countItem', $id)->assertNotified('Quantité manquante');
        expect(($this->item)('Huile')->is_counted)->toBeFalse();
    }
    ($this->page)()->call('countItem', $id)->assertNotified('Quantité manquante');

    ($this->page)()->set("counts.{$id}", '0')->call('countItem', $id)->assertNotified('Comptage enregistré');
    expect(($this->item)('Huile')->is_counted)->toBeTrue()->and((float) ($this->item)('Huile')->quantity_difference)->toBe(-20.0);
});

it('laisse « Voir » consulter, sans démarrer, compter ni valider', function () {
    ($this->loginWith)(['inventory.view']);
    $view = fn () => Livewire::test(ViewInventory::class, ['record' => $this->inventory->id])->assertOk();
    $items = fn () => Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $this->inventory->fresh(), 'pageClass' => ViewInventory::class])->assertOk();

    $view()->assertActionHidden('start')->assertActionHidden('cancel')->assertActionVisible('print');
    Livewire::test(ListInventories::class)->assertOk()->assertTableActionHidden('start', $this->inventory)->assertTableActionHidden('cancel', $this->inventory);

    $this->inventory->start();
    $view()->assertActionHidden('count')->assertActionHidden('submit');
    $items()->assertTableActionHidden('quickCount', ($this->item)('Riz'));
    ($this->page)()->assertForbidden();

    ($this->item)('Huile')->count(17);
    $items()->assertTableActionHidden('reset', ($this->item)('Huile'));
    $this->inventory->refresh()->submitForValidation();
    $view()->assertActionHidden('validate');
    Livewire::test(ListInventories::class)->assertTableActionHidden('validate', $this->inventory);
    expect(($this->stock)('Huile'))->toBe(20.0);
});

it('donne ces boutons à « Gérer » et à « Modifier »', function (string $permission) {
    ($this->loginWith)(['inventory.view', $permission]);
    $view = fn () => Livewire::test(ViewInventory::class, ['record' => $this->inventory->id]);
    $view()->assertActionVisible('start');
    $this->inventory->start();
    $view()->assertActionVisible('count')->assertActionVisible('submit');
    ($this->page)()->assertOk();
    $this->inventory->submitForValidation();
    $view()->assertActionVisible('validate');
})->with(['inventory.manage', 'inventory.update']);

it('retire le comptage à qui perd le droit pendant que la page est ouverte', function () {
    $user = ($this->loginWith)(['inventory.manage']);
    $this->inventory->start();
    $id = ($this->item)('Riz')->id;
    $page = ($this->page)()->set("counts.{$id}", 5);
    $user->roles()->first()->permissions()->sync([]);
    $this->actingAs($user->fresh());

    $page->call('countItem', $id)->assertForbidden();
    expect(($this->item)('Riz')->is_counted)->toBeFalse();
});

it('ne touche ni à l’inventaire d’une autre entreprise, ni à un inventaire déjà soumis', function () {
    [, , $other] = ($this->makeShop)('Boutique Koffi');
    ($this->loginWith)(['inventory.manage']);
    $other->update(['status' => 'in_progress']);
    $this->inventory->start();
    $foreign = ($this->item)('Riz', $other);
    ($this->page)()->set("counts.{$foreign->id}", 1)->call('countItem', $foreign->id);
    expect($foreign->fresh()->is_counted)->toBeFalse();

    $id = ($this->item)('Riz')->id;
    $page = ($this->page)()->set("counts.{$id}", 1);
    $this->inventory->submitForValidation();
    $page->call('countItem', $id)->assertForbidden();
    expect(($this->item)('Riz')->is_counted)->toBeFalse();
});

it('ne présente pas un produit non compté comme perdu', function () {
    ($this->loginWith)(['inventory.manage']);
    expect((float) $this->inventory->fresh()->value_difference)->toBe(0.0);
    $this->inventory->start();
    ($this->item)('Huile')->count(17);
    expect((float) $this->inventory->fresh()->value_difference)->toBe(-54000.0);

    ($this->page)()->assertSee('2 article(s) non compté(s)');
    $view = Livewire::test(ViewInventory::class, ['record' => $this->inventory->id])->assertSee('Sur les articles comptés uniquement');
    $view->mountAction('submit')->assertSee('2 article(s) non compté(s)')->callMountedAction();
    Livewire::test(ViewInventory::class, ['record' => $this->inventory->id])->mountAction('validate')->assertSee('2 article(s) non compté(s)')->callMountedAction();
    expect(($this->stock)('Huile'))->toBe(17.0)->and(($this->stock)('Riz'))->toBe(20.0)->and(($this->stock)('Lait'))->toBe(8.0);
});

it('recalcule les anciens inventaires incomplets sans toucher aux autres', function () {
    $this->inventory->start();
    ($this->item)('Huile')->count(17);
    [, , $complete] = ($this->makeShop)('Boutique Complète');
    $complete->items->each->count(5);
    $before = $complete->fresh()->value_difference;
    $this->inventory->refresh()->update(['value_difference' => -414000]);

    (require database_path('migrations/2026_12_24_000004_recalculate_inventory_value_difference.php'))->up();
    expect((float) $this->inventory->fresh()->value_difference)->toBe(-54000.0)
        ->and($complete->fresh()->value_difference)->toBe($before);
});

it('met l’avancement à jour dès le premier comptage', function () {
    ($this->loginWith)(['inventory.manage']);
    $this->inventory->start();
    $id = ($this->item)('Riz')->id;
    $page = ($this->page)()->set("counts.{$id}", 20)->call('countItem', $id);
    expect($page->get('record')->items_counted)->toBe(1);
    $page->assertSee('33.3%')->call('resetItem', $id)->assertSee('0%')->assertDontSee('33.3%');

    // Même chose sur la fiche, quand on compte depuis le tableau des articles
    Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $this->inventory->fresh(), 'pageClass' => ViewInventory::class])
        ->callTableAction('quickCount', ($this->item)('Riz'), ['quantity' => -1])->assertHasTableActionErrors(['quantity']);
    $view = Livewire::test(ViewInventory::class, ['record' => $this->inventory->id])->assertDontSee('33.3%');
    Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $this->inventory->fresh(), 'pageClass' => ViewInventory::class])
        ->callTableAction('quickCount', ($this->item)('Riz'), ['quantity' => 20])->assertHasNoTableActionErrors()->assertDispatched('inventory-counted');
    $view->dispatch('inventory-counted')->assertSee('33.3%');
});

it('repère chaque ligne de comptage pour que les quantités suivent leur produit', function () {
    ($this->loginWith)(['inventory.manage']);
    $this->inventory->start();
    $page = ($this->page)();
    foreach ($this->inventory->items as $item) {
        $page->assertSeeHtml('wire:key="item-' . $item->id . '"');
    }
});

it('valide tout ou rien quand un produit bloque', function () {
    ($this->loginWith)(['inventory.manage']);
    $this->inventory->start();
    foreach (['Riz' => 18, 'Huile' => 3, 'Lait' => 10] as $name => $quantity) {
        ($this->item)($name)->count($quantity);
    }
    $this->inventory->refresh()->submitForValidation();
    $huile = ($this->item)('Huile')->product_id;
    $this->warehouse->adjustStock($huile, -10, 'sale', 'Vente après le comptage');
    $movements = StockMovement::withoutGlobalScopes()->count();
    $validate = fn () => Livewire::test(ViewInventory::class, ['record' => $this->inventory->id])->callAction('validate');

    foreach ([1, 2] as $try) {
        $validate();
        expect($this->inventory->fresh()->status)->toBe('pending_validation')
            ->and([($this->stock)('Riz'), ($this->stock)('Huile'), ($this->stock)('Lait')])->toBe([20.0, 10.0, 8.0])
            ->and(StockMovement::withoutGlobalScopes()->count())->toBe($movements);
    }
    expect(fn () => $this->inventory->fresh()->validate())->toThrow(Exception::class, 'Huile : le stock a changé');

    // L'obstacle levé, une seule correction par produit
    $this->warehouse->adjustStock($huile, 10, 'adjustment_in', 'Retour');
    $validate();
    expect($this->inventory->fresh()->status)->toBe('validated')
        ->and([($this->stock)('Riz'), ($this->stock)('Huile'), ($this->stock)('Lait')])->toBe([18.0, 3.0, 10.0]);
});

it('ne corrige pas le stock deux fois depuis une copie périmée', function () {
    ($this->loginWith)(['inventory.manage']);
    $this->inventory->start();
    ($this->item)('Huile')->count(17);
    $this->inventory->refresh()->submitForValidation();
    $stale = $this->inventory->fresh();
    $this->inventory->validate();

    expect(fn () => $stale->validate())->toThrow(Exception::class, 'en attente de validation')
        ->and(($this->stock)('Huile'))->toBe(17.0);
});

it('ouvre la fiche selon le droit et l’entrepôt, même par son adresse', function () {
    $status = function (User $user): int {
        Filament::setTenant(null);

        return $this->actingAs($user->fresh())->get(route('inventories.print', $this->inventory->id))->baseResponse->getStatusCode();
    };
    expect($status(($this->loginWith)(['inventory.view'])))->toBe(200)
        ->and($status(($this->loginWith)(['inventory.manage'])))->toBe(200)
        ->and($status(($this->loginWith)([])))->toBe(403)
        ->and($status(($this->loginWith)(['inventory.create'])))->toBe(403);

    $elsewhere = ($this->loginWith)(['inventory.view']);
    $elsewhere->warehouses()->detach();
    expect($status($elsewhere))->toBe(403);

    // L'administrateur ouvre tout dans son entreprise, sans entrepôt attribué, mais rien ailleurs
    $admin = fn (Company $company) => tap(User::factory()->create(), function (User $user) use ($company) {
        $company->users()->attach($user->id);
        $role = Role::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'slug' => 'admin'], ['name' => 'Administrateur']);
        $user->roles()->attach($role->id, ['company_id' => $company->id]);
    });
    expect($status($admin($this->company)))->toBe(200)
        ->and($status($admin(($this->makeShop)('Boutique Koffi')[0])))->toBe(403)
        ->and($status(User::factory()->create(['is_super_admin' => true])))->toBe(200);
});

it('imprime le bon de transfert au nom de l’entreprise', function () {
    $user = ($this->loginWith)(['transfers.view']);
    $depot = Warehouse::create(['company_id' => $this->company->id, 'name' => 'Dépôt', 'code' => 'DEP', 'type' => 'warehouse', 'is_active' => true]);
    $transfer = StockTransfer::create(['company_id' => $this->company->id, 'reference' => 'TR-1', 'source_warehouse_id' => $this->warehouse->id, 'destination_warehouse_id' => $depot->id, 'status' => 'draft', 'transfer_date' => now(), 'requested_by' => $user->id]);
    Filament::setTenant(null);
    $this->get(route('stock-transfers.print', $transfer->id))->assertOk()->assertSee('Boutique Awa')->assertDontSee('GestStock');
});

it('imprime la fiche au nom de l’entreprise', function () {
    ($this->loginWith)(['inventory.view']);
    Filament::setTenant(null);
    $this->get(route('inventories.print', $this->inventory->id))->assertOk()
        ->assertSee('Boutique Awa')->assertDontSee('GestStock')->assertSee('articles comptés uniquement');
});
