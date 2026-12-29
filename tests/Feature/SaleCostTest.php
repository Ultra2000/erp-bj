<?php

use App\Http\Controllers\AccountingReportController;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActivityReportService;
use App\Services\PosService;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\PdfText;

/*
 * Prix d'achat gardé au moment de la vente. Riz : acheté 1 000, vendu 1 500, sans TVA.
 */
beforeEach(function () {
    $this->travelTo('2026-01-10 10:00:00');

    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $this->company->update(['settings' => ['modules' => ['accounting' => true, 'sales' => true, 'pos' => true, 'purchases' => true, 'stock' => true]]]);
    $this->user = User::factory()->create();
    $this->user->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->syncWithoutDetaching([$this->user->id]);
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->shop = Warehouse::getDefault($this->company->id)
        ?? Warehouse::create(['company_id' => $this->company->id, 'code' => 'BTQ', 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);
    $this->supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste', 'email' => 'grossiste@example.test']);
    $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Awa', 'phone' => '0197000001', 'address' => 'Cotonou']);
    $this->product = function (string $name, int $cost) {
        $product = Product::create([
            'company_id' => $this->company->id, 'name' => $name, 'supplier_id' => $this->supplier->id,
            'purchase_price' => $cost, 'price' => 1500, 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'vat_category' => 'B',
            'prices_include_vat' => false, 'stock' => 0, 'min_stock' => 1, 'unit' => 'pièce',
        ]);
        $this->shop->adjustStock($product->id, 100, 'initial', 'Stock de départ');

        return $product;
    };
    $this->rice = ($this->product)('Riz', 1000);

    $this->sell = function (Product $product, float $quantity = 1, array $more = []): Sale {
        $sale = Sale::create($more + [
            'company_id' => $this->company->id, 'warehouse_id' => $this->shop->id, 'customer_id' => $this->customer->id,
            'payment_method' => 'cash', 'status' => 'completed', 'type' => 'invoice', 'discount_percent' => 0,
        ]);
        $sale->items()->create(['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => 1500, 'vat_rate' => 0, 'vat_category' => 'B']);
        $sale->calculateTotal();

        return $sale->fresh();
    };
    $this->buy = function (Product $product, int $price, float $discount = 0): Purchase {
        $purchase = Purchase::create(['company_id' => $this->company->id, 'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->shop->id, 'status' => 'pending', 'payment_method' => 'cash', 'discount_percent' => $discount]);
        $purchase->items()->create(['product_id' => $product->id, 'quantity' => 10, 'unit_price' => $price, 'vat_rate' => 0]);
        $purchase->refresh()->update(['status' => 'completed']);

        return $purchase;
    };
    $this->profit = fn (string $from, string $to) => (new ActivityReportService($this->company->id, $from, $to))->profitByProduct()[0] ?? null;
    $this->cost = fn (Sale $sale) => DB::table('sale_items')->where('sale_id', $sale->id)->value('unit_cost');
});

it('garde le bénéfice de janvier quand le prix d’achat change en mars', function () {
    ($this->sell)($this->rice, 10);
    $this->travelTo('2026-03-05 10:00:00');
    ($this->buy)($this->rice, 1200);
    ($this->sell)($this->rice, 10);

    expect((float) $this->rice->fresh()->purchase_price_ht)->toBe(1200.0)
        ->and(($this->profit)('2026-01-01', '2026-01-31'))->toMatchArray(['cost' => 10000.0, 'profit' => 5000.0])
        ->and(($this->profit)('2026-03-01', '2026-03-31'))->toMatchArray(['cost' => 12000.0, 'profit' => 3000.0])
        ->and(($this->profit)('2026-01-01', '2026-03-31'))->toMatchArray(['qty' => 20.0, 'cost' => 22000.0, 'profit' => 8000.0]);
});

it('garde aussi le prix d’achat des ventes de la caisse, sans le montrer au caissier', function () {
    $session = CashSession::openSession($this->company->id, $this->user->id, 20000);
    $result = app(PosService::class)->recordSale($this->company->id, $session, [['product_id' => $this->rice->id, 'quantity' => 2]], 'cash', null, null, 0, $this->shop);
    $sale = Sale::latest('id')->first();

    expect((float) ($this->cost)($sale))->toBe(1000.0)
        ->and(json_encode($result))->not->toContain('unit_cost')
        ->and($sale->load('items')->toJson())->not->toContain('unit_cost');
});

it('prend le prix du jour où la vente en attente est terminée', function () {
    $sale = ($this->sell)($this->rice, 1, ['status' => 'pending']);
    ($this->buy)($this->rice, 1200);
    $sale->update(['status' => 'completed']);

    expect((float) ($this->cost)($sale))->toBe(1200.0);
});

it('garde le prix quand la quantité est corrigée, et le change si l’article est remplacé', function () {
    $sale = ($this->sell)($this->rice);
    ($this->buy)($this->rice, 1200);
    $sale->items()->first()->update(['quantity' => 3]);
    expect((float) ($this->cost)($sale))->toBe(1000.0);

    $oil = ($this->product)('Huile', 700);
    $sale->items()->first()->update(['product_id' => $oil->id]);
    expect((float) ($this->cost)($sale))->toBe(700.0);
});

it('annule exactement le bénéfice quand un avoir est fait après un changement de prix', function () {
    $sale = ($this->sell)($this->rice, 2);
    ($this->buy)($this->rice, 1200);
    $note = ($this->sell)($this->rice, 2, ['type' => 'credit_note', 'parent_id' => $sale->id]);

    expect((float) ($this->cost)($note))->toBe(1000.0)
        ->and(($this->profit)('2026-01-01', '2026-01-31'))->toMatchArray(['qty' => 0.0, 'cost' => 0.0, 'profit' => 0.0]);
});

it('utilise le prix de la fiche quand il a été rempli après la vente', function () {
    $gift = ($this->product)('Cadeau', 0);
    $sale = ($this->sell)($gift, 2);
    expect(($this->cost)($sale))->toBeNull()
        ->and(($this->profit)('2026-01-01', '2026-01-31'))->toMatchArray(['cost' => 0.0, 'no_cost' => true]);

    $gift->update(['purchase_price' => 600]);
    expect(($this->profit)('2026-01-01', '2026-01-31'))->toMatchArray(['cost' => 1200.0, 'profit' => 1800.0, 'no_cost' => false]);
});

it('estime le prix d’achat des ventes déjà faites', function () {
    $before = ($this->sell)($this->rice);
    $this->travelTo('2026-02-01 10:00:00');
    ($this->buy)($this->rice, 1100, 10); // 990 après remise
    $this->travelTo('2026-02-10 10:00:00');
    $between = ($this->sell)($this->rice);
    $this->travelTo('2026-03-01 10:00:00');
    ($this->buy)($this->rice, 1200);
    $after = ($this->sell)($this->rice);
    $note = ($this->sell)($this->rice, 1, ['type' => 'credit_note', 'parent_id' => $between->id]);
    $gift = ($this->sell)(($this->product)('Cadeau', 0));
    DB::table('sale_items')->update(['unit_cost' => null]);

    (require database_path('migrations/2026_12_29_000001_add_unit_cost_to_sale_items.php'))->up();

    expect(array_map(fn ($sale) => (float) ($this->cost)($sale), [$before, $between, $after, $note]))->toBe([1200.0, 990.0, 1200.0, 990.0])
        ->and(($this->cost)($gift))->toBeNull();

    // Relancée, elle ne touche pas aux prix déjà gardés
    DB::table('sale_items')->where('sale_id', $after->id)->update(['unit_cost' => 1]);
    (require database_path('migrations/2026_12_29_000001_add_unit_cost_to_sale_items.php'))->up();
    expect((float) ($this->cost)($after))->toBe(1.0);
});

it('affiche le même bénéfice dans la synthèse et la rentabilité, sans compter le stock comme une perte', function () {
    ($this->sell)($this->rice, 10, ['discount_percent' => 3.33]);
    ($this->buy)($this->rice, 5000); // gros achat pas encore vendu
    Expense::create(['company_id' => $this->company->id, 'amount' => 1500, 'spent_at' => now()->toDateString()]);
    $request = new Request(['company_id' => $this->company->id, 'start_date' => '2026-01-01', 'end_date' => '2026-01-31']);
    $controller = app(AccountingReportController::class);
    $summary = $controller->financialReportPreview($request)->getData()['summary'];

    // 15 000 − 3,33 % = 14 501 (ou 14 500 selon l'arrondi) − 10 000 de coût
    $gross = $summary['revenue'] - 10000;
    expect($summary)->toMatchArray(['cost' => 10000.0, 'gross_profit' => $gross, 'net_result' => $gross - 1500, 'missing_cost' => false])
        ->and($gross)->toBeGreaterThan(4000.0);

    $amount = number_format($gross, 0, ',', ' ');
    $text = PdfText::of($controller->financialReport($request)->getContent());
    expect($text)->toContain("BÉNÉFICE BRUT {$amount} FCFA")->toContain('COÛT DES ARTICLES VENDUS 10 000 FCFA')
        ->toContain('Ce n\'est pas votre bénéfice')->not->toContain('RÉSULTAT SIMPLIFIÉ')
        ->and(PdfText::of($controller->profitReport($request)->getContent()))->toContain("BÉNÉFICE BRUT {$amount} FCFA");
});
