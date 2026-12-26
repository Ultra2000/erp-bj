<?php

use App\Filament\Resources\SaleResource\Pages\CreateSale;
use App\Filament\Resources\SaleResource\Pages\EditSale;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Vente « En attente » : ce qu'on change à l'écran est bien ce qui est vendu,
 * même quand on passe à « Terminée » dans le même enregistrement.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Awa', 'slug' => 'boutique-awa', 'currency' => 'XOF', 'is_active' => true]);
    $this->admin = User::factory()->create();
    $this->admin->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->attach($this->admin->id);
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->rice = Product::create(['company_id' => $this->company->id, 'name' => 'Riz', 'price' => 4000, 'stock' => 50, 'unit' => 'sac', 'vat_rate_sale' => 0]);
    $this->oil = Product::create(['company_id' => $this->company->id, 'name' => 'Huile', 'price' => 1200, 'stock' => 30, 'unit' => 'bidon', 'vat_rate_sale' => 0]);
    $this->warehouse = Warehouse::getDefault($this->company->id);
    $this->sale = Sale::create([
        'company_id' => $this->company->id, 'warehouse_id' => $this->warehouse->id, 'type' => 'invoice', 'status' => 'pending', 'payment_method' => 'cash',
        'customer_id' => Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam'])->id,
    ]);
    $this->sale->items()->create(['product_id' => $this->rice->id, 'quantity' => 20, 'unit_price' => 4000, 'vat_rate' => 0, 'total_price' => 80000]);

    $this->page = Livewire::test(EditSale::class, ['record' => $this->sale->id]);
    $this->line = array_key_first($this->page->get('data.items'));
    $this->stock = fn (Product $product) => (float) $this->warehouse->getProductStock($product->id);
});

it('vend la nouvelle quantité quand on termine la vente en même temps', function () {
    $this->page->set("data.items.{$this->line}.quantity", 10)->set('data.aib_rate', 'A')
        ->fillForm(['status' => 'completed'])->call('save')->assertHasNoFormErrors();

    $sale = $this->sale->fresh();
    expect($sale->status)->toBe('completed')->and((float) $sale->total)->toBe(40000.0)->and((float) $sale->aib_amount)->toBe(400.0)
        ->and((float) $sale->items()->sole()->quantity)->toBe(10.0)
        ->and(($this->stock)($this->rice))->toBe(40.0)
        ->and(StockMovement::where('type', 'sale')->count())->toBe(1);
});

it('tient compte d’un article ajouté, d’un article retiré et de la remise', function () {
    $this->page->set('data.items', ['nouvelle' => ['product_id' => $this->oil->id, 'quantity' => 5, 'unit_price' => 1200, 'vat_rate' => 0, 'vat_category' => 'S', 'total_price' => 6000]])
        ->set('data.discount_amount_input', 1000)
        ->fillForm(['status' => 'completed'])->call('save')->assertHasNoFormErrors();

    expect((float) $this->sale->fresh()->total)->toBe(5000.0)
        ->and(($this->stock)($this->rice))->toBe(50.0)->and(($this->stock)($this->oil))->toBe(25.0);
});

it('ne sort le stock qu’une fois, au moment où la vente est terminée', function () {
    $this->page->set("data.items.{$this->line}.quantity", 10)->call('save')->assertHasNoFormErrors();
    expect((float) $this->sale->fresh()->total)->toBe(40000.0)->and(($this->stock)($this->rice))->toBe(50.0);

    Livewire::test(EditSale::class, ['record' => $this->sale->id])->fillForm(['status' => 'completed'])->call('save')->assertHasNoFormErrors();
    expect(($this->stock)($this->rice))->toBe(40.0);
});

it('laisse la vente comme avant si le stock ne suffit pas', function () {
    $line = fn (int $quantity) => ['product_id' => $this->rice->id, 'quantity' => $quantity, 'unit_price' => 4000, 'vat_rate' => 0, 'vat_category' => 'S', 'total_price' => 4000 * $quantity];
    $this->page->set('data.items', ['a' => $line(30), 'b' => $line(30)])->fillForm(['status' => 'completed'])->call('save')->assertNotified('Stock insuffisant');

    $sale = $this->sale->fresh();
    expect($sale->status)->toBe('pending')->and((float) $sale->total)->toBe(80000.0)->and((float) $sale->items()->sole()->quantity)->toBe(20.0)
        ->and(($this->stock)($this->rice))->toBe(50.0)->and(StockMovement::where('type', 'sale')->count())->toBe(0);
});

it('garde un prix tapé à la main, et suit le prix de gros pour un prix normal', function () {
    $this->rice->update(['wholesale_price' => 3800, 'wholesale_price_ht' => 3800, 'min_wholesale_qty' => 30]);
    $price = fn () => (float) $this->page->get("data.items.{$this->line}.unit_price");

    $this->page->set("data.items.{$this->line}.quantity", 30);
    expect($price())->toBe(3800.0);
    $this->page->set("data.items.{$this->line}.quantity", 10);
    expect($price())->toBe(4000.0);

    $this->page->set("data.items.{$this->line}.unit_price", 3500)->set("data.items.{$this->line}.quantity", 40);
    expect($price())->toBe(3500.0);
    $this->page->assertSee('140 000 XOF')->call('save')->assertHasNoFormErrors();
    expect((float) $this->sale->fresh()->total)->toBe(140000.0);
});

it('affiche sur une nouvelle vente le total qui sera enregistré, TVA et remise comprises', function () {
    $lamp = Product::create(['company_id' => $this->company->id, 'name' => 'Lampe', 'price' => 2500, 'stock' => 20, 'unit' => 'pièce', 'vat_rate_sale' => 18]);
    $page = Livewire::test(CreateSale::class)->fillForm(['customer_id' => $this->sale->customer_id, 'warehouse_id' => $this->warehouse->id, 'payment_method' => 'cash']);
    $page->set('data.items', ['a' => ['product_id' => null, 'quantity' => 1]])->set('data.items.a.product_id', $lamp->id)->set('data.items.a.quantity', 3)
        ->set('data.discount_amount_input', 850);

    // 7 500 HT + 1 350 de TVA = 8 850, moins 850
    $page->assertSee('6 780 XOF')->assertSee('1 220 XOF')->assertSee('8 000 XOF')->call('create')->assertHasNoFormErrors();
    $sale = Sale::latest('id')->first();
    expect([(int) $sale->total_ht, (int) $sale->total_vat, (int) $sale->total])->toBe([6780, 1220, 8000]);
});
