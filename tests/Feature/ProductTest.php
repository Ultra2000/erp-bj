<?php

use App\Filament\Pages\ImportProducts;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\ProductResource\RelationManagers\WarehousesRelationManager;
use App\Imports\ProductImport;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;

beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $user = User::factory()->create(['name' => 'Awa']);
    $user->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->syncWithoutDetaching([$user->id]);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->shop = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->first()
        ?? Warehouse::create(['company_id' => $this->company->id, 'code' => 'BTQ', 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);
    $this->depot = Warehouse::create(['company_id' => $this->company->id, 'code' => 'DEP', 'name' => 'Dépôt', 'type' => 'warehouse', 'is_active' => true]);
    $this->supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste Riz', 'email' => 'riz@example.test']);
    $this->rice = Product::create([
        'company_id' => $this->company->id, 'name' => 'Riz', 'barcode' => '3017620422003', 'description' => 'Sac blanc', 'purchase_price' => 3200,
        'price' => 4000, 'stock' => 10, 'min_stock' => 5, 'unit' => 'sac', 'supplier_id' => $this->supplier->id,
    ]);

    $this->sell = function (): void {
        $customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam', 'email' => 'mariam@example.test']);
        $sale = Sale::create(['company_id' => $this->company->id, 'customer_id' => $customer->id, 'warehouse_id' => $this->shop->id, 'status' => 'completed', 'type' => 'invoice']);
        $sale->items()->create(['product_id' => $this->rice->id, 'quantity' => 1, 'unit_price' => 4000, 'unit_price_ht' => 4000, 'vat_rate' => 0, 'total_price' => 4000]);
    };
    $this->import = function (array $rows): ProductImport {
        $import = new ProductImport($this->company->id);
        $import->collection(collect($rows)->map(fn (array $row) => collect($row)));

        return $import;
    };
    $this->importCsv = function (string $content): ProductImport {
        $file = tempnam(sys_get_temp_dir(), 'imp') . '.csv';
        file_put_contents($file, $content);
        $import = new ProductImport($this->company->id, isCsv: true);
        Excel::import($import, $file);
        unlink($file);

        return $import;
    };
    $this->named = fn (string $name): ?Product => Product::where('name', $name)->first();
    $this->panel = fn () => Livewire::test(WarehousesRelationManager::class, ['ownerRecord' => $this->rice, 'pageClass' => EditProduct::class]);
    $this->userWith = function (array $rights): User {
        $user = User::factory()->create();
        $this->company->users()->attach($user->id);
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Essai', 'slug' => 'essai']);
        foreach ($rights as $right) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $right], ['name' => $right, 'module' => 'products', 'action' => 'x'])->id);
        }
        $user->roles()->attach($role->id, ['company_id' => $this->company->id]);

        return $user->fresh();
    };
});

it('trouve à la caisse le code-barres du fabricant et le code interne', function () {
    $pos = app(PosService::class);

    expect($pos->getProductByBarcode($this->company->id, '3017620422003', $this->shop)['name'])->toBe('Riz')
        ->and($pos->getProductByBarcode($this->company->id, $this->rice->code, $this->shop)['name'])->toBe('Riz')
        ->and($pos->getProductByBarcode($this->company->id, '999999', $this->shop))->toBeNull()
        ->and($pos->getProductByBarcode($this->company->id, '', $this->shop))->toBeNull()
        ->and($pos->searchProducts($this->company->id, '30176204', $this->shop))->toHaveCount(1);
});

it('ne prend pas le code-barres d’une autre entreprise', function () {
    $other = Company::create(['name' => 'Autre', 'slug' => 'autre', 'currency' => 'XOF', 'is_active' => true]);

    expect(app(PosService::class)->getProductByBarcode($other->id, '3017620422003'))->toBeNull();
});

it('refuse de supprimer depuis la fiche un produit déjà vendu', function () {
    ($this->sell)();

    Livewire::test(EditProduct::class, ['record' => $this->rice->id])->callAction('delete')->assertNotified('Suppression impossible');
    $this->rice->delete();

    expect(Product::find($this->rice->id))->not->toBeNull()
        ->and(DB::table('sale_items')->count())->toBe(1);
});

it('supprime encore un produit jamais vendu', function () {
    Livewire::test(EditProduct::class, ['record' => $this->rice->id])->callAction('delete');

    expect(Product::find($this->rice->id))->toBeNull();
});

it('garde ce que le fichier ne contient pas', function () {
    $import = ($this->import)([['nom' => 'Riz', 'prix_vente' => 4500, 'stock' => 99, 'description' => '']]);

    expect($import->getUpdatedCount())->toBe(1)
        ->and($this->rice->fresh()->only(['price', 'purchase_price', 'min_stock', 'barcode', 'description', 'supplier_id', 'unit']))->toBe([
            'price' => 4500, 'purchase_price' => 3200, 'min_stock' => $this->rice->fresh()->min_stock, 'barcode' => '3017620422003',
            'description' => 'Sac blanc', 'supplier_id' => $this->supplier->id, 'unit' => 'sac',
        ])
        ->and((float) $this->rice->fresh()->min_stock)->toBe(5.0)
        ->and($this->shop->getProductStock($this->rice->id))->toBe(10.0);
});

it('lit les nombres écrits à la française', function (string $written, ?float $value) {
    expect(ProductImport::parseNumber($written))->toBe($value);
})->with([
    ['1500', 1500.0], ['1.500', 1500.0], ['1,500', 1500.0], ['1 500 F', 1500.0], ["1\u{202F}500 FCFA", 1500.0], ['1.250.000', 1250000.0],
    ['1.500,50', 1500.5], ['1,500.50', 1500.5], ['5,5 %', 5.5], ['18%', 18.0], ['0.5', 0.5], ['-5', -5.0], ['à voir', null],
]);

it('n’ajoute la TVA qu’une fois et classe le produit dans le bon groupe', function () {
    ($this->import)([
        ['nom' => 'Savon', 'prix_vente' => 1000, 'tva_vente' => 18, 'prix_ttc' => 'Non', 'prix_gros' => 800, 'qte_min_gros' => 6],
        ['nom' => 'Huile', 'prix_vente' => 1180, 'tva_vente' => 18, 'prix_ttc' => 'Oui'],
        ['nom' => 'Sel', 'prix_vente' => 300],
    ]);

    expect(($this->named)('Savon')->sale_price_ttc)->toBe(1180.0)
        ->and(($this->named)('Savon')->wholesale_price_ttc)->toBe(944.0)
        ->and(($this->named)('Huile')->sale_price_ht)->toBe(1000.0)
        ->and(($this->named)('Huile')->sale_price_ttc)->toBe(1180.0)
        ->and(($this->named)('Huile')->vat_category)->toBe('A')
        ->and(($this->named)('Sel')->vat_category)->toBe('B');
});

it('refuse une valeur négative ou une ligne en double et signale un fournisseur inconnu', function () {
    $import = ($this->import)([
        ['nom' => 'Sel', 'prix_vente' => 300, 'stock' => '-5'],
        ['nom' => 'Thé', 'prix_vente' => 500, 'code_barre' => '777'],
        ['nom' => 'Café', 'prix_vente' => 900, 'code_barre' => '777'],
        ['nom' => '', 'prix_vente' => null],
        ['nom' => 'Lait', 'prix_vente' => 700, 'fournisseur' => 'Inconnu'],
        ['nom' => 'Pain'],
    ]);

    expect($import->getImportedCount())->toBe(2)
        ->and($import->getImportErrors())->toHaveCount(3)
        ->and($import->getImportErrors()[0])->toContain('Ligne 2 (Sel)', 'Stock', '-5')
        ->and($import->getImportErrors()[1])->toContain('Ligne 4 (Café)', 'ligne 3')
        ->and($import->getImportErrors()[2])->toContain('Ligne 7 (Pain)', 'Prix de vente')
        ->and($import->getWarnings())->toHaveCount(1)
        ->and($import->getWarnings()[0])->toContain('Inconnu')
        ->and(($this->named)('Thé')->price)->toBe(500);
});

it('lit un CSV sans abîmer les prix ni les zéros du code-barres', function () {
    $import = ($this->importCsv)("nom;prix_vente;stock;code_barre\nCahier écolier;1.500;1.200;0012345678905\n");

    expect($import->getImportErrors())->toBe([])
        ->and(($this->named)('Cahier écolier')->only(['price', 'barcode']))->toBe(['price' => 1500, 'barcode' => '0012345678905'])
        ->and($this->shop->getProductStock(($this->named)('Cahier écolier')->id))->toBe(1200.0);
});

it('importe le modèle téléchargé depuis la page', function () {
    $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('produits.xlsx', Excel::raw(new App\Exports\ProductTemplateExport, \Maatwebsite\Excel\Excel::XLSX));

    Livewire::test(ImportProducts::class)->fillForm(['file' => $file])->call('import')
        ->assertSet('importedCount', 3)->assertSet('errors', [])->assertSee('À vérifier');

    expect(($this->named)('Savon Palmolive 250ml')->vat_category)->toBe('A')
        ->and(($this->named)('Savon Palmolive 250ml')->sale_price_ttc)->toBe(1200.0);
});

it('réserve l’import et les étiquettes à ceux qui en ont le droit', function (array $rights, bool $import, int $labels) {
    $this->actingAs(($this->userWith)($rights));

    expect(ImportProducts::canAccess())->toBe($import);
    $this->get(route('products.labels.print', ['ids' => $this->rice->id]))->assertStatus($labels);
})->with([
    'aucun droit' => [[], false, 404],
    'lecture' => [['products.view'], false, 200],
    'création sans modification' => [['products.view', 'products.create'], false, 200],
    'création et modification' => [['products.view', 'products.create', 'products.edit'], true, 200],
]);

it('imprime les étiquettes sur le nombre de colonnes demandé, au prix de la caisse', function () {
    $this->rice->update(['prices_include_vat' => false, 'vat_rate_sale' => 18, 'price' => 1000]);
    $html = view('pdf.product-labels', [
        'labels' => array_fill(0, 4, $this->rice->fresh()), 'generatedAt' => \Illuminate\Support\Carbon::parse('2026-01-05 21:30', 'UTC'),
        'columns' => 3, 'showPrice' => true, 'prices' => [$this->rice->id => '1 180 FCFA'],
    ])->render();

    expect(substr_count($html, '<tr>'))->toBe(2)
        ->and(substr_count($html, 'class="empty"'))->toBe(2)
        ->and($html)->toContain('3017620422003', '1 180 FCFA', '05/01/2026 à 22:30')
        ->and($html)->not->toContain('googleapis');
    $this->get(route('products.labels.print', ['ids' => $this->rice->id, 'q' => $this->rice->id . ':4', 'price' => 1]))->assertOk();
});

it('imprime le même nombre d’étiquettes pour chaque produit coché', function () {
    $oil = Product::create(['company_id' => $this->company->id, 'name' => 'Huile', 'price' => 1200, 'unit' => 'bouteille']);

    Livewire::test(ListProducts::class)->loadTable()
        ->callTableBulkAction('print_labels', [$this->rice, $oil], ['quantity' => 6, 'columns' => 3])
        ->assertHasNoTableBulkActionErrors()
        ->assertRedirectContains(urlencode("{$this->rice->id}:6"));
});

it('ajuste le stock depuis la fiche en laissant une trace', function () {
    ($this->panel)()->callTableAction('adjust_stock', $this->shop, ['type' => 'remove', 'quantity' => 4, 'reason' => 'Casse'])
        ->assertHasNoTableActionErrors()->assertNotified('Stock ajusté');
    ($this->panel)()->callTableAction('adjust_stock', $this->shop, ['type' => 'set', 'quantity' => 8]);
    ($this->panel)()->callTableAction('adjust_stock', $this->shop, ['type' => 'remove', 'quantity' => 50])->assertNotified('Ajustement impossible');

    expect($this->shop->getProductStock($this->rice->id))->toBe(8.0)
        ->and(StockMovement::orderBy('id')->get()->map(fn ($m) => [$m->type, (int) $m->quantity, (int) $m->quantity_after])->all())
        ->toBe([['initial', 10, 10], ['adjustment_out', -4, 6], ['adjustment_in', 2, 8]]);
});

it('réserve « Ajuster le stock » de la liste à ceux qui gèrent le stock ou les produits', function (array $rights, bool $allowed) {
    $user = ($this->userWith)(['products.view', ...$rights]);
    $user->warehouses()->attach($this->shop->id);
    $this->actingAs($user->fresh());

    $list = Livewire::test(ListProducts::class)->loadTable()->assertCanSeeTableRecords([$this->rice]);
    if ($allowed) {
        $list->callTableAction('adjust_stock', $this->rice, ['warehouse_id' => $this->shop->id, 'new_quantity' => 6, 'reason' => 'Casse'])
            ->assertHasNoTableActionErrors()->assertNotified('Stock ajusté');
    } else {
        // Même appelée directement, sans passer par le bouton, l'action ne fait rien
        $list->assertTableActionHidden('adjust_stock', $this->rice)
            ->call('mountTableAction', 'adjust_stock', (string) $this->rice->id)
            ->set('mountedTableActionsData.0', ['warehouse_id' => $this->shop->id, 'new_quantity' => 6, 'reason' => 'Casse'])
            ->call('callMountedTableAction');
    }

    expect($this->shop->getProductStock($this->rice->id))->toBe($allowed ? 6.0 : 10.0);
})->with([
    'lecture seule' => [[], false],
    'création seule' => [['products.create'], false],
    'gérer le stock' => [['products.stock'], true],
    'modifier les produits' => [['products.edit'], true],
]);

it('ajoute le produit à un entrepôt sans pouvoir en effacer le stock', function () {
    ($this->panel)()->callTableAction('attach', data: ['warehouse_id' => $this->depot->id, 'quantity' => 7])->assertHasNoTableActionErrors();

    expect($this->depot->getProductStock($this->rice->id))->toBe(7.0)
        ->and(StockMovement::where('warehouse_id', $this->depot->id)->count())->toBe(1);
    ($this->panel)()->assertTableActionDoesNotExist('detach');
});

it('filtre le stock bas sur la quantité réelle', function () {
    $this->shop->adjustStock($this->rice->id, -8, 'adjustment_out', 'Casse');
    $oil = Product::create(['company_id' => $this->company->id, 'name' => 'Huile', 'price' => 1200, 'stock' => 20, 'min_stock' => 5]);

    Livewire::test(ListProducts::class)->loadTable()->filterTable('low_stock', true)
        ->assertCanSeeTableRecords([$this->rice])->assertCanNotSeeTableRecords([$oil])
        ->filterTable('low_stock', false)
        ->assertCanSeeTableRecords([$oil])->assertCanNotSeeTableRecords([$this->rice]);
    Livewire::test(ListProducts::class)->loadTable()->sortTable('warehouse_stock')
        ->assertCanSeeTableRecords([$this->rice, $oil], inOrder: true);
    expect(Livewire::test(ListProducts::class)->loadTable()->sortTable('warehouse_stock')->instance()->getTableRecords()->pluck('name')->all())->toBe(['Riz', 'Huile']);
});

it('refuse un prix ou un stock négatif et un code-barres déjà pris', function () {
    Livewire::test(CreateProduct::class)
        ->fillForm(['name' => 'Double', 'barcode' => ' 3017620422003 ', 'price' => -50, 'purchase_price' => -1, 'stock' => -3, 'min_stock' => -1, 'unit' => 'sac'])
        ->call('create')
        ->assertHasFormErrors(['barcode', 'price', 'purchase_price', 'stock', 'min_stock'])
        ->assertSee('déjà celui du produit « Riz »');
    Livewire::test(EditProduct::class, ['record' => $this->rice->id])->fillForm(['price' => 4200])->call('save')->assertHasNoFormErrors();

    expect(($this->named)('Double'))->toBeNull()->and($this->rice->fresh()->price)->toBe(4200);
});

it('dit si le prix de la liste est TTC ou HT', function () {
    $this->rice->update(['prices_include_vat' => true, 'vat_rate_sale' => 18, 'price' => 1180]);

    Livewire::test(ListProducts::class)->loadTable()
        ->assertTableColumnHasDescription('price', 'TTC', $this->rice)
        ->assertDontSee('Vente HT');
});
