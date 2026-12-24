<?php

use App\Filament\Resources\StockTransferResource;
use App\Filament\Resources\StockTransferResource\Pages\CreateStockTransfer;
use App\Filament\Resources\StockTransferResource\Pages\EditStockTransfer;
use App\Filament\Resources\StockTransferResource\Pages\ListStockTransfers;
use App\Filament\Resources\StockTransferResource\Pages\ReceiveStockTransfer;
use App\Filament\Resources\StockTransferResource\Pages\ViewStockTransfer;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Awa', 'slug' => 'boutique-awa', 'currency' => 'XOF', 'is_active' => true]);
    [$this->depot, $this->shop, $this->third] = collect(['Dépôt', 'Boutique', 'Autre boutique'])
        ->map(fn ($name, $i) => Warehouse::create(['company_id' => $this->company->id, 'name' => $name, 'code' => "W{$i}", 'type' => 'store', 'is_active' => true]))->all();
    $this->transfer = StockTransfer::create(['company_id' => $this->company->id, 'reference' => 'TR-1', 'source_warehouse_id' => $this->depot->id, 'destination_warehouse_id' => $this->shop->id, 'status' => 'draft', 'transfer_date' => now()]);

    $this->userWith = function (array $slugs, array $warehouses = [], ?Company $company = null, ?string $roleSlug = null): User {
        $company ??= $this->company;
        $role = Role::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'slug' => $roleSlug ?? 'role-' . uniqid()], ['name' => 'Rôle']);
        foreach ($slugs as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => 'transfers', 'action' => str($slug)->after('.')])->id);
        }
        $user = User::factory()->create();
        $company->users()->attach($user->id);
        $user->roles()->attach($role->id, ['company_id' => $company->id]);
        $user->warehouses()->attach(collect($warehouses)->pluck('id'));

        return $user;
    };
    // Dépôt : 30 cartons d'huile et 5 sacs de riz
    $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste', 'email' => 'grossiste@example.test']);
    [$this->oil, $this->rice] = collect(['Huile' => 30, 'Riz' => 5])->map(function ($quantity, $name) use ($supplier) {
        $product = Product::create(['company_id' => $this->company->id, 'name' => $name, 'supplier_id' => $supplier->id, 'purchase_price' => 1000, 'purchase_price_ht' => 1000, 'price' => 1000, 'sale_price_ht' => 1000, 'stock' => 0, 'min_stock' => 1, 'unit' => 'carton', 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'prices_include_vat' => false]);
        $this->depot->adjustStock($product->id, $quantity, 'initial', 'Départ');

        return $product;
    })->values()->all();
    $this->login = function (User $user): User {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        return $user;
    };
    $this->fill = function (array $lines, string $status = 'approved'): StockTransfer {
        foreach ($lines as [$product, $quantity]) {
            $this->transfer->items()->create(['product_id' => $product->id, 'quantity_requested' => $quantity, 'unit_cost' => 1000]);
        }
        $this->transfer->update(['status' => $status]);

        return $this->transfer;
    };
    $this->stock = fn (Warehouse $warehouse, Product $product) => $warehouse->getProductStock($product->id);
    $this->view = fn () => Livewire::test(ViewStockTransfer::class, ['record' => $this->transfer->id]);
    $this->receivePage = fn () => Livewire::test(ReceiveStockTransfer::class, ['record' => $this->transfer->id]);
    // Hors du panneau Filament, comme dans un vrai navigateur
    $this->slip = function (User $user) {
        Filament::setTenant(null);

        return $this->actingAs($user->fresh())->get(route('stock-transfers.print', $this->transfer->id))->baseResponse->getStatusCode();
    };
});

it('ouvre le bon à qui voit les transferts dans l’un des deux entrepôts', function () {
    expect(($this->slip)(($this->userWith)(['transfers.view'], [$this->depot])))->toBe(200)
        ->and(($this->slip)(($this->userWith)(['transfers.view'], [$this->shop])))->toBe(200)
        ->and(($this->slip)(($this->userWith)(['transfers.create'], [$this->shop])))->toBe(200)
        ->and(($this->slip)(($this->userWith)([], [], null, 'admin')))->toBe(200)
        ->and(($this->slip)(User::factory()->create(['is_super_admin' => true])))->toBe(200);
});

it('refuse le bon sans le droit, sans l’entrepôt, ou depuis une autre entreprise', function () {
    $other = Company::create(['name' => 'Boutique Koffi', 'slug' => 'boutique-koffi', 'currency' => 'XOF', 'is_active' => true]);

    expect(($this->slip)(($this->userWith)([], [$this->depot])))->toBe(403)
        ->and(($this->slip)(($this->userWith)(['transfers.view'], [$this->third])))->toBe(403)
        ->and(($this->slip)(($this->userWith)(['transfers.view'])))->toBe(403)
        ->and(($this->slip)(($this->userWith)([], [], $other, 'admin')))->toBe(403);

    auth()->logout();
    $this->get(route('stock-transfers.print', $this->transfer->id))->assertRedirect();
});

it('n’expédie rien si un seul produit manque, même en réessayant', function () {
    ($this->login)(($this->userWith)(['transfers.create'], [$this->depot]));
    ($this->fill)([[$this->oil, 10], [$this->rice, 8]]);

    foreach ([1, 2] as $try) {
        ($this->view)()->callAction('ship')->assertNotified('Erreur');
    }

    expect(($this->stock)($this->depot, $this->oil))->toBe(30.0)
        ->and(($this->stock)($this->depot, $this->rice))->toBe(5.0)
        ->and($this->transfer->fresh()->status)->toBe('approved')
        ->and((float) $this->transfer->items()->sum('quantity_shipped'))->toBe(0.0)
        ->and(StockMovement::withoutGlobalScopes()->where('type', 'transfer_out')->count())->toBe(0)
        ->and(fn () => $this->transfer->ship())->toThrow(Exception::class, 'Riz : stock insuffisant dans Dépôt (5 disponible, 8 demandé)');
});

it('déroule un transfert complet, avec une réception en deux fois', function () {
    ($this->login)(($this->userWith)(['transfers.create', 'transfers.approve'], [$this->depot, $this->shop]));
    ($this->fill)([[$this->oil, 10], [$this->rice, 5]], 'draft');
    [$oil, $rice] = $this->transfer->items()->orderBy('id')->pluck('id')->all();

    ($this->view)()->callAction('submit')->callAction('approve')->callAction('ship')->assertNotified('Transfert expédié');
    expect(($this->stock)($this->depot, $this->oil))->toBe(20.0)
        ->and(($this->stock)($this->shop, $this->oil))->toBe(0.0)
        ->and($this->transfer->fresh()->status)->toBe('in_transit');

    ($this->receivePage)()->set("quantities.{$oil}", '9')->call('receive')->assertNotified('Transfert réceptionné');
    expect(($this->stock)($this->shop, $this->oil))->toBe(9.0)
        ->and(($this->stock)($this->shop, $this->rice))->toBe(5.0)
        ->and($this->transfer->fresh()->status)->toBe('partial')
        ->and($this->transfer->fresh()->received_date)->toBeNull();

    ($this->receivePage)()->assertSet("quantities.{$oil}", 1.0)->call('receiveAll');
    expect(($this->stock)($this->shop, $this->oil))->toBe(10.0)
        ->and($this->transfer->fresh()->status)->toBe('completed')
        ->and($this->transfer->fresh()->received_date)->not->toBeNull();
});

it('refuse de recevoir plus que l’attendu, une quantité négative ou rien du tout', function () {
    ($this->login)(($this->userWith)(['transfers.create'], [$this->depot, $this->shop]));
    ($this->fill)([[$this->rice, 2], [$this->oil, 5]])->ship();
    [$rice, $oil] = $this->transfer->items()->orderBy('id')->pluck('id')->all();

    foreach (['50', '5.01', '-1', 'abc'] as $quantity) {
        ($this->receivePage)()->set("quantities.{$oil}", $quantity)->call('receive')->assertNotified('Erreur');
    }
    ($this->receivePage)()->set("quantities.{$rice}", '')->set("quantities.{$oil}", '0')->call('receive')->assertNotified('Erreur');

    // Le riz, correct, n'est pas entré non plus
    expect(($this->stock)($this->shop, $this->rice))->toBe(0.0)
        ->and(($this->stock)($this->shop, $this->oil))->toBe(0.0)
        ->and($this->transfer->fresh()->status)->toBe('in_transit')
        ->and($this->transfer->fresh()->received_by)->toBeNull();
});

it('ne bouge pas le stock deux fois depuis deux pages ouvertes', function () {
    ($this->login)(($this->userWith)(['transfers.create'], [$this->depot, $this->shop]));
    ($this->fill)([[$this->oil, 10]]);
    $stale = StockTransfer::find($this->transfer->id);
    $this->transfer->ship();
    expect(fn () => $stale->ship())->toThrow(Exception::class, 'ne peut pas être expédié')
        ->and(($this->stock)($this->depot, $this->oil))->toBe(20.0);

    [$first, $second] = [($this->receivePage)(), ($this->receivePage)()];
    $first->call('receive');
    $second->call('receive')->assertNotified('Erreur');
    expect(($this->stock)($this->shop, $this->oil))->toBe(10.0);
});

it('expédie aussi le stock rangé dans des emplacements', function () {
    ($this->login)(($this->userWith)([], [], null, 'admin'));
    $shelf = WarehouseLocation::create(['warehouse_id' => $this->depot->id, 'code' => 'A1', 'name' => 'Rayon A1', 'is_active' => true]);
    $this->depot->adjustStock($this->rice->id, 4, 'initial', 'Départ', $shelf->id);
    ($this->fill)([[$this->rice, 9]])->ship();

    expect(($this->stock)($this->depot, $this->rice))->toBe(0.0)
        ->and((float) $this->transfer->items()->first()->quantity_shipped)->toBe(9.0);
});

it('bloque dès la saisie une quantité supérieure au stock', function () {
    ($this->login)(($this->userWith)(['transfers.create'], [$this->depot, $this->shop]));
    $undo = Repeater::fake();
    $create = fn (array $quantities) => Livewire::test(CreateStockTransfer::class)
        ->fillForm(['source_warehouse_id' => $this->depot->id])
        ->fillForm(['destination_warehouse_id' => $this->shop->id, 'items' => array_map(fn ($q) => ['product_id' => $this->oil->id, 'quantity_requested' => $q, 'unit_cost' => 1000], $quantities)])
        ->call('create');

    $create([31])->assertHasFormErrors(['items.0.quantity_requested']);
    $create([20, 11])->assertHasFormErrors(['items.0.quantity_requested', 'items.1.quantity_requested']);
    expect(StockTransfer::count())->toBe(1);

    $create([30])->assertHasNoFormErrors();
    expect(StockTransfer::latest('id')->first()->total_quantity)->toEqual(30);
    $undo();
});

it('laisse « Voir » consulter, sans rien déclencher', function () {
    ($this->login)(($this->userWith)(['transfers.view'], [$this->depot, $this->shop]));
    ($this->fill)([[$this->oil, 5]], 'draft');

    foreach (['draft' => ['edit', 'submit', 'approve', 'cancel'], 'approved' => ['ship', 'cancel'], 'in_transit' => ['receive']] as $status => $actions) {
        $this->transfer->update(['status' => $status]);
        $page = ($this->view)()->assertOk();
        $list = Livewire::test(ListStockTransfers::class);
        foreach ($actions as $action) {
            $page->assertActionHidden($action);
            $action === 'submit' || $list->assertTableActionHidden($action, $this->transfer);
        }
    }
    ($this->receivePage)()->assertRedirect(StockTransferResource::getUrl('view', ['record' => $this->transfer]));
    expect(StockTransferResource::canCreate())->toBeFalse();
});

it('réserve l’approbation au droit « Approuver », et chaque étape à son entrepôt', function () {
    ($this->fill)([[$this->oil, 5]], 'pending');

    ($this->login)(($this->userWith)(['transfers.create'], [$this->depot]));
    ($this->view)()->assertActionHidden('approve')->assertActionVisible('edit')->assertActionVisible('cancel');
    ($this->login)(($this->userWith)(['transfers.approve'], [$this->shop]));
    ($this->view)()->assertActionHidden('approve');
    ($this->login)(($this->userWith)(['transfers.approve'], [$this->depot]));
    ($this->view)()->callAction('approve');
    expect($this->transfer->fresh()->status)->toBe('approved');
    Livewire::test(EditStockTransfer::class, ['record' => $this->transfer->id])->assertForbidden();

    ($this->login)(($this->userWith)(['transfers.create'], [$this->shop]));
    ($this->view)()->assertActionHidden('ship')->assertActionHidden('cancel');
    $this->transfer->ship();
    ($this->view)()->assertActionVisible('receive');
    ($this->login)(($this->userWith)(['transfers.create'], [$this->depot]));
    ($this->view)()->assertActionHidden('receive');
});

it('retire la réception à qui perd le droit pendant que la page est ouverte', function () {
    $user = ($this->login)(($this->userWith)(['transfers.create'], [$this->depot, $this->shop]));
    ($this->fill)([[$this->oil, 5]])->ship();
    $page = ($this->receivePage)();
    $user->warehouses()->detach($this->shop->id);

    $page->call('receive')->assertForbidden();
    expect(($this->stock)($this->shop, $this->oil))->toBe(0.0);
});

it('montre le menu Transferts aux rôles livrés « Gestionnaire » et « Magasinier »', function (string $slug) {
    // Entreprise existante : le rôle peut créer, sans « Voir »
    $role = Role::withoutGlobalScopes()->where('company_id', $this->company->id)->where('slug', $slug)->firstOrFail();
    $role->permissions()->sync([Permission::firstOrCreate(['slug' => 'transfers.create'], ['name' => 'Créer', 'module' => 'transfers', 'action' => 'create'])->id]);
    ($this->login)(($this->userWith)([], [$this->depot], null, $slug));
    expect(StockTransferResource::shouldRegisterNavigation())->toBeTrue();
    Livewire::test(ListStockTransfers::class)->assertOk()->assertCanSeeTableRecords([$this->transfer]);

    // Nouvelle entreprise : « Voir » est coché d'office
    Permission::firstOrCreate(['slug' => 'transfers.view'], ['name' => 'Voir', 'module' => 'transfers', 'action' => 'view']);
    $new = Company::create(['name' => 'Boutique Neuve', 'slug' => 'boutique-neuve', 'currency' => 'XOF', 'is_active' => true]);
    expect(Role::withoutGlobalScopes()->where('company_id', $new->id)->where('slug', $slug)->first()->hasPermission('transfers.view'))->toBeTrue();
})->with(['manager', 'magasinier']);
