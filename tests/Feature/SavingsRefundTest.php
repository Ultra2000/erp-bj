<?php

use App\Filament\Caisse\Pages\SalesHistory;
use App\Filament\Pages\TontineOverview;
use App\Filament\Pages\TontineReports;
use App\Filament\Resources\SaleResource\Pages\ListSales;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SavingsTransaction;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosService;
use App\Support\SaleRefund;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * L'épargne utilisée pour payer une vente annulée revient au client, une seule
 * fois. Produit : 4 000 F sans TVA. Mariam a déposé 10 000 F.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $user = User::factory()->create(['name' => 'Awa']);
    $user->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->syncWithoutDetaching([$user->id]);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->first()
        ?? Warehouse::create(['company_id' => $this->company->id, 'code' => 'BTQ', 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);
    $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste', 'email' => 'grossiste@example.test']);
    $this->product = Product::create([
        'company_id' => $this->company->id, 'name' => 'Riz', 'supplier_id' => $supplier->id,
        'purchase_price' => 3200, 'purchase_price_ht' => 3200, 'price' => 4000, 'sale_price_ht' => 4000,
        'stock' => 100, 'min_stock' => 1, 'unit' => 'sac', 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'prices_include_vat' => false,
    ]);
    $this->warehouse->adjustStock($this->product->id, 100, 'initial', 'Stock de départ');

    $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam', 'email' => 'mariam@example.test']);
    $this->customer->deposit(10000, ['payment_method' => 'cash']);
    $this->session = CashSession::openSession($this->company->id, $user->id, 20000);

    $this->sell = function (int $savings, ?float $paid = null): Sale {
        $result = app(PosService::class)->recordSale(
            companyId: $this->company->id, session: $this->session, items: [['product_id' => $this->product->id, 'quantity' => 1]],
            paymentMethod: 'cash', customerId: $this->customer->id, warehouse: $this->warehouse, amountPaid: $paid, savingsAmount: $savings,
        );
        expect($result['success'])->toBeTrue();

        return Sale::withoutGlobalScopes()->latest('id')->first();
    };
    $this->balance = fn (): int => (int) $this->customer->fresh()->savings_balance;
    $this->credit = fn (Sale $sale) => Livewire::test(ListSales::class)->callTableAction('credit_note', $sale)->assertHasNoTableActionErrors();
});

it("remet sur l'épargne ce qui a payé la vente, et seulement cela", function (int $savings) {
    $sale = ($this->sell)($savings);
    expect(($this->balance)())->toBe(10000 - $savings);

    ($this->credit)($sale)->assertNotified('Épargne remise au client');
    $note = $sale->creditNotes()->first();
    $refund = SavingsTransaction::where('type', 'refund')->sole();

    expect(($this->balance)())->toBe(10000)
        ->and($refund->amount)->toBe($savings)
        ->and($refund->balance_after)->toBe(10000)
        ->and($refund->reference)->toBe($note->invoice_number)
        ->and((float) $this->session->fresh()->recalculate()->expected_amount)->toBe(20000.0);
})->with(['partie' => [3000], 'totalité' => [4000]]);

it("rend l'épargne utilisée plus tard pour régler la facture", function () {
    $sale = ($this->sell)(0, 1000.0);
    app(PosService::class)->payInvoice($this->company->id, $this->session, $sale->id, 3000, 'savings');
    expect(($this->balance)())->toBe(7000);

    ($this->credit)($sale->fresh());
    expect(($this->balance)())->toBe(10000);
});

it("ne crée aucun mouvement d'épargne quand elle n'a pas servi", function () {
    ($this->credit)(($this->sell)(0));
    expect(($this->balance)())->toBe(10000)->and(SavingsTransaction::where('type', 'refund')->count())->toBe(0);
});

it("rend l'épargne quand la vente est annulée depuis la caisse", function (string $way) {
    $sale = ($this->sell)(3000);
    if ($way === 'historique') {
        Livewire::test(SalesHistory::class)->call('cancelSale', $sale->id);
    } else {
        expect(app(PosService::class)->cancelSale($this->company->id, $sale->id))->toMatchArray(['success' => true, 'savings_restored' => 3000]);
    }

    expect($sale->fresh()->status)->toBe('cancelled')->and(($this->balance)())->toBe(10000)
        ->and((float) $this->session->fresh()->recalculate()->expected_amount)->toBe(20000.0);
})->with(['historique', 'service']);

it('ne rembourse jamais deux fois', function () {
    $sale = ($this->sell)(3000);
    ($this->credit)($sale);
    $note = $sale->creditNotes()->first();
    $stock = (float) $this->product->fresh()->stock;

    // Ni la vente, ni son avoir ne peuvent encore être annulés
    foreach ([$sale, $note] as $document) {
        expect(app(PosService::class)->cancelSale($this->company->id, $document->id)['success'])->toBeFalse();
        Livewire::test(SalesHistory::class)->call('cancelSale', $document->id);
        expect($document->fresh()->status)->toBe('completed');
    }
    expect(SaleRefund::restoreSavings($sale, 'X', 'X'))->toBe(0)
        ->and(($this->balance)())->toBe(10000)
        ->and((float) $this->product->fresh()->stock)->toBe($stock)
        ->and((float) $this->session->fresh()->recalculate()->expected_amount)->toBe(20000.0);
});

it("déduit l'épargne rendue du total « utilisés »", function () {
    ($this->sell)(1000);
    ($this->credit)(($this->sell)(3000));

    expect(TontineOverview::buildData($this->company->id, null, null)['used_month'])->toBe(1000)
        ->and(TontineReports::buildData($this->company->id, null, null)['used'])->toBe(1000);

    $captured = [];
    foreach (['savings-statement' => 'purchases', 'savings-movements' => 'purchases', 'tontine-summary' => 'used', 'tontine' => 'used_month'] as $view => $key) {
        view()->composer("reports.{$view}", function ($v) use (&$captured, $view, $key) {
            $captured[$view] = $v->getData()[$key];
        });
    }
    $this->get(route('tontine.statement', $this->customer->id))->assertOk();
    $this->get(route('reports.savings-movements', $this->company->id))->assertOk();
    $this->get(route('reports.tontine-summary', $this->company->id))->assertOk();
    $this->get(route('tontine.export', $this->company->id))->assertOk();

    expect($captured)->toEqual(['savings-statement' => 1000, 'savings-movements' => 1000, 'tontine-summary' => 1000, 'tontine' => 1000]);
});
