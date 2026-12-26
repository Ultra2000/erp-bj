<?php

use App\Filament\Resources\PurchaseResource\Pages\CreatePurchase;
use App\Filament\Resources\PurchaseResource\Pages\EditPurchase;
use App\Filament\Resources\PurchaseResource\Pages\ListPurchases;
use App\Filament\Resources\PurchaseResource\Pages\ViewPurchase;
use App\Filament\Resources\PurchaseResource\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\PurchaseResource\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\SupplierResource\Pages\CreateSupplier;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use Filament\Facades\Filament;
use Livewire\Livewire;

/* Achats : riz acheté 3 200 F et huile 900 F jusqu'ici, stock vide. */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Awa', 'slug' => 'boutique-awa', 'currency' => 'XOF', 'is_active' => true]);
    $this->shop = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->first();
    $this->depot = Warehouse::create(['company_id' => $this->company->id, 'name' => 'Dépôt', 'code' => 'DEP', 'is_active' => true]);
    $this->supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste']);
    [$this->rice, $this->oil] = collect(['Riz' => 3200, 'Huile' => 900])->map(fn ($cost, $name) => Product::create([
        'company_id' => $this->company->id, 'name' => $name, 'supplier_id' => $this->supplier->id, 'purchase_price' => $cost, 'price' => $cost + 500,
        'stock' => 0, 'min_stock' => 1, 'unit' => 'sac', 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'prices_include_vat' => false,
    ]))->values()->all();

    $this->login = function (array $slugs, ?Warehouse $warehouse = null): User {
        $role = Role::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Rôle', 'slug' => 'role-' . uniqid()]);
        foreach ($slugs as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => 'purchases', 'action' => str($slug)->after('.')])->id);
        }
        $user = User::factory()->create();
        $this->company->users()->attach($user->id);
        $user->roles()->attach($role->id, ['company_id' => $this->company->id]);
        $user->warehouses()->attach(($warehouse ?? $this->shop)->id);
        $this->actingAs($user);

        return $user;
    };
    $admin = User::factory()->create(['is_super_admin' => true]);
    $this->company->users()->attach($admin->id);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->line = fn (Product $product, $quantity, $price, $vat = 0) => ['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => $price, 'vat_rate' => $vat];
    $this->form = fn (array $lines, string $status = 'completed', array $data = []) => Livewire::test(CreatePurchase::class)
        ->fillForm($data + ['supplier_id' => $this->supplier->id, 'warehouse_id' => $this->shop->id, 'status' => $status, 'payment_method' => 'cash'])
        ->set('data.items', $lines);
    $this->buy = function (array $lines, string $status = 'completed', array $data = []): Purchase {
        ($this->form)($lines, $status, $data)->call('create')->assertHasNoFormErrors();

        return Purchase::latest('id')->first();
    };
    // Modifie l'achat depuis sa page ; $change reçoit les lignes et rend les nouvelles
    $this->edit = function (Purchase $purchase, array $data = [], ?Closure $change = null) {
        $page = Livewire::test(EditPurchase::class, ['record' => $purchase->id]);
        if ($change) {
            $page->set('data.items', $change($page->get('data.items')));
        }

        if ($data) {
            $page->fillForm($data);
        }

        return $page->call('save')->assertHasNoFormErrors();
    };
    $this->stock = fn (Product $product, ?Warehouse $warehouse = null) => ($warehouse ?? $this->shop)->getProductStock($product->id);
    $this->sell = fn (Product $product, $quantity) => $this->shop->adjustStock($product->id, -$quantity, 'sale', 'Vente');
    $this->firstLine = fn (array $values) => function (array $items) use ($values) {
        $key = array_key_first($items);
        $items[$key] = $values + $items[$key];

        return $items;
    };
    $this->pay = fn (Purchase $purchase, $amount) => Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $purchase->fresh(), 'pageClass' => EditPurchase::class])
        ->callTableAction('create', data: ['amount' => $amount, 'payment_date' => now()->toDateString(), 'payment_method' => 'mobile_money']);
});

it('fait entrer la marchandise une seule fois, quand l\'achat est terminé', function () {
    $purchase = ($this->buy)([($this->line)($this->rice, 5, 3200)], 'pending');
    expect(($this->stock)($this->rice))->toBe(0.0);

    // Dans le même enregistrement : quantité corrigée, ligne ajoutée et achat terminé
    ($this->edit)($purchase, ['status' => 'completed'], fn ($items) => (($this->firstLine)(['quantity' => 8]))($items) + ['new' => ($this->line)($this->oil, 4, 900)]);
    expect(($this->stock)($this->rice))->toBe(8.0)->and(($this->stock)($this->oil))->toBe(4.0)
        ->and($purchase->fresh()->total)->toBe(8 * 3200 + 4 * 900);

    ($this->edit)($purchase, ['notes' => 'Livré par Paul']);
    expect(($this->stock)($this->rice))->toBe(8.0)->and(StockMovement::where('type', 'purchase')->count())->toBe(2);
});

it('annule un achat et reprend tout le stock', function () {
    $purchase = ($this->buy)([($this->line)($this->rice, 10, 3500), ($this->line)($this->oil, 5, 900)]);
    ($this->edit)($purchase, ['status' => 'cancelled']);
    expect($purchase->fresh()->status)->toBe('cancelled')
        ->and(($this->stock)($this->rice))->toBe(0.0)->and(($this->stock)($this->oil))->toBe(0.0);
});

it('refuse d\'annuler ou de supprimer un achat déjà vendu en partie, sans rien changer', function () {
    $purchase = ($this->buy)([($this->line)($this->oil, 5, 900), ($this->line)($this->rice, 10, 3500)]);
    ($this->sell)($this->rice, 4);
    $unchanged = fn () => expect($purchase->fresh()->status)->toBe('completed')
        ->and($purchase->items()->count())->toBe(2)
        ->and(($this->stock)($this->rice))->toBe(6.0)->and(($this->stock)($this->oil))->toBe(5.0);

    ($this->edit)($purchase, ['status' => 'cancelled'])->assertNotified('Achat non modifié')->assertFormSet(['status' => 'completed']);
    $unchanged();
    Livewire::test(EditPurchase::class, ['record' => $purchase->id])->callAction('delete')->assertNotified('Achat non supprimé');
    $unchanged();
    Livewire::test(ListPurchases::class)->loadTable()->callTableAction('delete', $purchase)->assertNotified('Achat non supprimé');
    $unchanged();
    Livewire::test(ListPurchases::class)->loadTable()->callTableBulkAction('delete', [$purchase])->assertNotified('Achat non supprimé');
    $unchanged();

    // Diminuer jusqu'à ce qui a été vendu reste possible
    ($this->edit)($purchase, [], fn ($items) => collect($items)->map(fn ($item) => $item['product_id'] == $this->rice->id ? ['quantity' => 4] + $item : $item)->all());
    expect(($this->stock)($this->rice))->toBe(0.0);
});

it('supprime un achat et reprend le stock, même rangé dans un emplacement', function () {
    $purchase = ($this->buy)([($this->line)($this->rice, 10, 3500)]);
    $location = WarehouseLocation::create(['warehouse_id' => $this->shop->id, 'company_id' => $this->company->id, 'name' => 'Rayon A', 'code' => 'A', 'is_active' => true]);
    DB::table('product_warehouse')->where('product_id', $this->rice->id)->update(['location_id' => $location->id]);

    Livewire::test(ListPurchases::class)->loadTable()->callTableAction('delete', $purchase);
    expect(Purchase::find($purchase->id))->toBeNull()->and(($this->stock)($this->rice))->toBe(0.0);
});

it('déplace le stock quand on corrige le produit, l\'entrepôt ou les lignes', function () {
    $purchase = ($this->buy)([($this->line)($this->rice, 10, 900)]);

    ($this->edit)($purchase, [], ($this->firstLine)(['product_id' => $this->oil->id]));
    expect(($this->stock)($this->rice))->toBe(0.0)->and(($this->stock)($this->oil))->toBe(10.0);

    ($this->edit)($purchase, ['warehouse_id' => $this->depot->id], ($this->firstLine)(['quantity' => 12]));
    expect(($this->stock)($this->oil))->toBe(0.0)->and(($this->stock)($this->oil, $this->depot))->toBe(12.0);

    ($this->edit)($purchase, [], fn ($items) => ['new' => ($this->line)($this->rice, 3, 3200)]);
    expect(($this->stock)($this->oil, $this->depot))->toBe(0.0)->and(($this->stock)($this->rice, $this->depot))->toBe(3.0);

    // Entrepôt et statut changés ensemble : le stock sort de l'endroit où il était entré
    ($this->edit)($purchase, ['warehouse_id' => $this->shop->id, 'status' => 'cancelled']);
    expect(($this->stock)($this->rice, $this->depot))->toBe(0.0)->and(($this->stock)($this->rice))->toBe(0.0);
});

it('ne montre les articles qu\'en lecture, sur la fiche', function () {
    $purchase = ($this->buy)([($this->line)($this->rice, 10, 3500)]);
    expect(ItemsRelationManager::canViewForRecord($purchase, EditPurchase::class))->toBeFalse()
        ->and(ItemsRelationManager::canViewForRecord($purchase, ViewPurchase::class))->toBeTrue();
    Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $purchase, 'pageClass' => ViewPurchase::class])
        ->assertCanSeeTableRecords($purchase->items)->assertTableActionDoesNotExist('create');
});

it('propose le prix d\'achat hors taxe et la TVA du produit', function () {
    $this->oil->update(['purchase_price' => 1180, 'vat_rate_purchase' => 18, 'prices_include_vat' => true]);
    $page = ($this->form)(['a' => ['product_id' => null, 'quantity' => 2]], 'pending')->set('data.items.a.product_id', $this->oil->id);
    expect((float) $page->get('data.items.a.unit_price'))->toBe(1000.0)
        ->and((float) $page->get('data.items.a.vat_rate'))->toBe(18.0)
        ->and((float) $page->get('data.items.a.total_price'))->toBe(2360.0);

    $page->set('data.items.a.product_id', $this->rice->id);
    expect((float) $page->get('data.items.a.unit_price'))->toBe(3200.0)
        ->and((float) $page->get('data.items.a.vat_rate'))->toBe(0.0)
        ->and((float) $page->get('data.items.a.total_price'))->toBe(6400.0);
});

it('rouvre un achat soldé quand son total augmente', function () {
    $purchase = ($this->buy)([($this->line)($this->rice, 10, 3500)]);
    ($this->pay)($purchase, 20000);
    expect($purchase->fresh()->payment_status)->toBe('partial');
    ($this->pay)($purchase, 15000);
    expect($purchase->fresh()->payment_status)->toBe('paid');

    ($this->edit)($purchase, [], ($this->firstLine)(['quantity' => 20]));
    expect($purchase->fresh()->payment_status)->toBe('partial')->and($purchase->fresh()->remaining_amount)->toBe(35000.0);

    ($this->edit)($purchase, [], ($this->firstLine)(['quantity' => 10]));
    expect($purchase->fresh()->payment_status)->toBe('paid');
});

it('réserve la facture d\'achat au droit et à l\'entrepôt', function () {
    $purchase = ($this->buy)([($this->line)($this->rice, 10, 3500)]);
    $open = function (array $slugs, Warehouse $warehouse) use ($purchase) {
        $user = ($this->login)($slugs, $warehouse);
        Filament::setTenant(null);

        return $this->actingAs($user->fresh())->get(route('purchases.invoice', $purchase->id))->baseResponse->getStatusCode();
    };
    expect($open(['products.view', 'pos.access'], $this->shop))->toBe(403)
        ->and($open(['purchases.view'], $this->depot))->toBe(403)
        ->and($open(['purchases.view'], $this->shop))->toBe(200);
});

it('laisse un magasinier autorisé créer et terminer un achat', function () {
    ($this->login)(['purchases.view', 'purchases.create', 'purchases.edit']);
    $this->shop->adjustStock($this->rice->id, 0, 'initial', 'Départ');
    $purchase = ($this->buy)([($this->line)($this->rice, 2, 3200)], 'pending');
    ($this->edit)($purchase, ['status' => 'completed']);
    expect(($this->stock)($this->rice))->toBe(2.0);
});

it('accepte un fournisseur connu par son seul téléphone, même depuis l\'achat', function () {
    Livewire::test(CreateSupplier::class)->fillForm(['name' => 'Maman Rose', 'phone' => '0197000000'])->call('create')->assertHasNoFormErrors();
    expect(Supplier::where('name', 'Maman Rose')->value('company_id'))->toBe($this->company->id);

    $page = Livewire::test(CreatePurchase::class)->callFormComponentAction('supplier_id', 'createOption', ['name' => 'Tonton Jean', 'phone' => '0196000000'])->assertHasNoFormComponentActionErrors();
    $supplier = Supplier::where('name', 'Tonton Jean')->first();
    expect($supplier->company_id)->toBe($this->company->id)->and((int) $page->get('data.supplier_id'))->toBe($supplier->id);
});

it('accepte une remise vide et une quantité à virgule, refuse un prix négatif ou un achat vide', function () {
    $purchase = ($this->buy)([($this->line)($this->rice, 2.5, 3000)], 'completed', ['discount_percent' => null, 'payment_method' => 'mobile_money']);
    expect($purchase->total)->toBe(7500)->and($purchase->items()->first()->quantity)->toBe(2.5)
        ->and(($this->stock)($this->rice))->toBe(2.5)->and($purchase->payment_method_label)->toBe('Mobile Money');

    ($this->form)(['a' => ($this->line)($this->rice, 1, -3000)])->call('create')->assertHasFormErrors(['items.a.unit_price']);
    ($this->form)([])->call('create')->assertHasFormErrors(['items']);
    expect(Purchase::count())->toBe(1);
});

it('met la fiche produit au dernier prix payé, sans toucher au prix de vente', function () {
    $purchase = ($this->buy)([($this->line)($this->rice, 10, 3500)], 'pending');
    expect($this->rice->fresh()->purchase_price)->toBe(3200);

    ($this->edit)($purchase, ['status' => 'completed']);
    expect($this->rice->fresh()->purchase_price)->toBe(3500)->and($this->rice->fresh()->price)->toBe(3700)->and($this->rice->fresh()->margin)->toBe(200.0);

    // Un achat plus récent fait foi, même si on corrige ensuite l'ancien
    ($this->buy)([($this->line)($this->rice, 1, 4000)], 'completed', ['discount_percent' => 10]);
    expect($this->rice->fresh()->purchase_price)->toBe(3600);
    ($this->edit)($purchase, [], ($this->firstLine)(['unit_price' => 3300]));
    expect($this->rice->fresh()->purchase_price)->toBe(3600);

    // Un prix corrigé à la main sur la fiche reste, si l'on ne touche qu'aux notes de l'achat
    $this->rice->fresh()->update(['purchase_price' => 3000]);
    ($this->edit)(Purchase::latest('id')->first(), ['notes' => 'Vu']);
    expect($this->rice->fresh()->purchase_price)->toBe(3000);
});

it('garde un prix d\'achat TTC stable d\'un achat à l\'autre', function () {
    $this->oil->update(['purchase_price' => 1000, 'vat_rate_purchase' => 18, 'prices_include_vat' => true]);
    ($this->buy)([($this->line)($this->oil, 1, 847, 18)]);
    expect($this->oil->fresh()->purchase_price)->toBe(1000);
    ($this->buy)([($this->line)($this->oil, 1, 2000, 18)]);
    expect($this->oil->fresh()->purchase_price)->toBe(2360)->and($this->oil->fresh()->purchase_price_ht)->toBe(2000.0);
});

it('additionne les lignes de la facture d’achat jusqu’au total', function (array $lines, $discount, array $expected) {
    $purchase = ($this->buy)($lines === ['mixte']
        ? [($this->line)($this->rice, 7, 3215), ($this->line)($this->oil, 3, 905, 18)]
        : [($this->line)($this->oil, 10, 1000, 18)], 'completed', ['discount_percent' => $discount]);
    $purchase->load(['items.product', 'supplier']);

    // Le PDF, puis l'aperçu à l'écran, qui regroupe la TVA sur une ligne
    $read = function (string $view) use ($purchase): array {
        $html = view($view, ['purchase' => $purchase, 'company' => $this->company, 'verificationUrl' => 'https://exemple.test', 'verificationCode' => 'abc'])->render();
        preg_match_all('#<(?:td|span) class="(?:totals-)?label">([^<]+)</(?:td|span)>\s*<(?:td|span) class="(?:totals-)?value[^"]*">([^<]+)</#u', $html, $rows, PREG_SET_ORDER);

        return collect($rows)->filter(fn ($row) => str_contains($row[2], 'XOF'))
            ->map(fn ($row) => [trim($row[1]), (float) str_replace([' ', ','], ['', '.'], $row[2])])->values()->all();
    };
    $pdf = $read('purchases.invoice-pdf');
    expect($pdf)->toBe($expected);

    $screen = collect($read('purchases.invoice'))->map(fn ($row) => $row[1]);
    $total = (float) $purchase->total;
    expect($screen->last())->toBe($total)->and($screen->slice(-3, 2)->sum())->toBe($total);
    if ($discount > 0) {
        expect($screen->take(2)->sum())->toBe($total)->and($screen)->toHaveCount(5);
    }
})->with([
    'avec remise' => [['simple'], 10, [['Total avant remise', 11800.0], ['Remise (10%)', -1180.0], ['Total HT', 9000.0], ['TVA déductible (18.0%)', 1620.0], ['TOTAL TTC', 10620.0]]],
    'sans remise' => [['simple'], 0, [['Total HT', 10000.0], ['TVA déductible (18.0%)', 1800.0], ['TOTAL TTC', 11800.0]]],
    // 22 505 + 2 715 HT, 489 de TVA : 25 709, moins 7,25 %
    'deux taux et remise à virgule' => [['mixte'], 7.25, [['Total avant remise', 25709.0], ['Remise (7,25%)', -1864.0], ['Total HT', 23392.0], ['TVA 0.0% (base 20 873,00)', 0.0], ['TVA 18.0% (base 2 519,00)', 453.0], ['TOTAL TTC', 23845.0]]],
]);
