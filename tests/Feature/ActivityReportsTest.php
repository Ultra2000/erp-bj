<?php

use App\Filament\Pages\AccountingReports;
use App\Filament\Resources\SaleResource\Pages\ListSales;
use App\Filament\Widgets\VatSummaryWidget;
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
use Livewire\Livewire;

/*
 * Ces tests passent par la vraie caisse et le vrai bouton « Générer un avoir » :
 * c'est là que les montants de l'avoir sont enregistrés (en positif).
 *
 * Produit de référence : 10 000 HT, TVA 18 % => 11 800 TTC. Coût d'achat 6 000.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $this->company->update(['settings' => ['modules' => ['accounting' => true, 'sales' => true, 'pos' => true, 'purchases' => true, 'stock' => true]]]);

    $this->user = User::factory()->create();
    $this->user->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->syncWithoutDetaching([$this->user->id]);

    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->first()
        ?? Warehouse::create(['company_id' => $this->company->id, 'code' => 'BTQ', 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);

    $this->supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste', 'email' => 'grossiste@example.test']);
    $this->product = Product::create([
        'company_id' => $this->company->id, 'name' => 'Riz', 'supplier_id' => $this->supplier->id,
        'purchase_price' => 6000, 'purchase_price_ht' => 6000, 'price' => 10000, 'sale_price_ht' => 10000,
        'stock' => 100, 'min_stock' => 1, 'unit' => 'sac', 'vat_rate_sale' => 18, 'vat_rate_purchase' => 18, 'prices_include_vat' => false,
    ]);
    $this->warehouse->adjustStock($this->product->id, 100, 'initial', 'Stock de départ');

    $this->session = CashSession::openSession($this->company->id, $this->user->id, 0);

    $this->sell = function (string $method = 'cash', float $discount = 0, int $quantity = 1): Sale {
        $lastId = (int) Sale::withoutGlobalScopes()->max('id');
        app(PosService::class)->recordSale($this->company->id, $this->session, [['product_id' => $this->product->id, 'quantity' => $quantity]], $method, $method === 'mixed' ? ['cash' => 11800 * $quantity] : null, null, $discount, $this->warehouse);
        $sale = Sale::withoutGlobalScopes()->latest('id')->first();
        expect($sale->id)->toBeGreaterThan($lastId);

        return $sale;
    };

    $this->credit = function (Sale $sale): Sale {
        Livewire::test(ListSales::class)->callTableAction('credit_note', $sale)->assertHasNoTableActionErrors();
        $note = Sale::withoutGlobalScopes()->latest('id')->first();
        expect($note->type)->toBe('credit_note');

        return $note;
    };

    $this->report = fn () => new ActivityReportService($this->company->id, now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString());

    $this->screen = function (): array {
        $page = new AccountingReports();
        $page->data = ['start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString()];

        return ['data' => $page->getReportData(), 'collected' => $page->getVatCollectedBreakdown()];
    };

    $this->pdfText = fn (string $view, array $data): string => preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(view($view, $data)->render())));
});

it('déduit un avoir des ventes et de la TVA', function () {
    ($this->sell)();
    ($this->credit)(($this->sell)());

    $totals = ($this->report)()->salesTotals();
    expect($totals['total_ttc'])->toBe(11800.0)
        ->and($totals['total_ht'])->toBe(10000.0)
        ->and($totals['total_tva'])->toBe(1800.0)
        ->and($totals['count'])->toBe(2)
        ->and($totals['credit_notes_count'])->toBe(1);

    $screen = ($this->screen)();
    expect($screen['data']['total_revenue'])->toBe(11800.0)
        ->and($screen['data']['vat_collected'])->toBe(1800.0)
        ->and($screen['collected'])->toHaveCount(1)
        ->and($screen['collected'][0]['base'])->toBe(10000.0)
        ->and($screen['collected'][0]['amount'])->toBe(1800.0);
});

it('déduit aussi un avoir ancien enregistré en négatif', function () {
    ($this->sell)();
    $note = ($this->credit)(($this->sell)());
    Sale::withoutGlobalScopes()->whereKey($note->id)->update(['total' => -11800, 'total_ht' => -10000, 'total_vat' => -1800]);

    expect(($this->report)()->salesTotals()['total_ttc'])->toBe(11800.0);
});

it('compte tous les modes de paiement', function () {
    foreach (['cash', 'mobile', 'mobile_money', 'card', 'mixed'] as $method) {
        ($this->sell)($method);
    }

    $data = ($this->screen)()['data'];
    expect($data['total_revenue'])->toBe(5 * 11800.0)
        ->and($data['mobile_income'])->toBe(2 * 11800.0)
        ->and($data['cash_income'] + $data['mobile_income'] + $data['income'] + $data['other_income'])->toBe($data['total_revenue']);
});

it('applique la remise globale au détail de TVA', function (float $discount) {
    ($this->sell)('cash', $discount, 3);
    ($this->sell)('cash', $discount, 7);

    $report = ($this->report)();
    $totals = $report->salesTotals();
    $rows = $report->vatCollected();

    expect($totals['total_tva'])->toBeLessThan(18000.0)
        ->and(array_sum(array_column($rows, 'amount')))->toBe($totals['total_tva'])
        ->and(array_sum(array_column($rows, 'base')))->toBe($totals['total_ht']);
})->with([10.0, 3.33, 12.5]);

it('déduit les dépenses et les achats', function () {
    ($this->sell)();
    Expense::create(['company_id' => $this->company->id, 'amount' => 3000, 'spent_at' => now()->toDateString()]);
    Expense::create(['company_id' => $this->company->id, 'amount' => 9999, 'spent_at' => now()->subMonths(2)->toDateString()]);
    $purchase = Purchase::create(['company_id' => $this->company->id, 'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->warehouse->id, 'status' => 'pending', 'payment_method' => 'cash']);
    Purchase::withoutGlobalScopes()->whereKey($purchase->id)->update(['status' => 'completed', 'total' => 2360, 'total_ht' => 2000, 'total_vat' => 360]);

    $data = ($this->screen)()['data'];
    expect($data['other_expenses'])->toBe(3000.0)
        ->and($data['expenses'])->toBe(2360.0)
        ->and($data['balance'])->toBe(11800.0 - 2360.0 - 3000.0)
        ->and($data['vat_to_pay'])->toBe(1440.0);
});

it("affiche une synthèse d'activité juste, qui ne se dit plus bilan", function () {
    ($this->sell)('mobile');
    ($this->credit)(($this->sell)());
    Expense::create(['company_id' => $this->company->id, 'amount' => 3000, 'spent_at' => now()->toDateString()]);

    $request = new Request(['company_id' => $this->company->id, 'start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString()]);
    $view = app(AccountingReportController::class)->financialReportPreview($request);
    $data = $view->getData();
    $text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($view->render()), ENT_QUOTES));

    expect($data['summary']['revenue'])->toBe(10000.0)
        ->and($data['summary']['net_result'])->toBe(7000.0)
        ->and(array_values($data['months'])[0]['sales_total'])->toBe(11800.0)
        ->and(array_values($data['months'])[0]['expenses_total'])->toBe(3000.0)
        ->and($text)->toContain("SYNTHÈSE D'ACTIVITÉ")->toContain('Mobile Money')->toContain('Avoirs déduits (1)')
        ->and($text)->not->toContain('BILAN COMPTABLE');
});

it('liste les avoirs en négatif dans le journal des ventes', function () {
    $note = ($this->credit)(($this->sell)());

    $text = ($this->pdfText)('reports.sales-journal', [
        'company' => $this->company,
        'sales' => ($this->report)()->sales()->with(['customer', 'items'])->get(),
        'totals' => ($this->report)()->salesTotals(),
        'startDate' => now()->toDateString(), 'endDate' => now()->toDateString(), 'generatedAt' => now(),
    ]);

    expect($text)->toContain($note->invoice_number . ' (avoir)')->toContain('-11 800,00 FCFA')->toContain('1 factures, 1 avoir(s) déduit(s))')->not->toContain('@if');
    expect(($this->report)()->salesTotals()['total_ttc'])->toBe(0.0);
});

it('retire les ventes annulées du rapport de rentabilité', function () {
    ($this->sell)();
    ($this->credit)(($this->sell)());

    $captured = null;
    view()->composer('reports.sales-profit', function ($view) use (&$captured) {
        $captured = $view->getData()['totals'];
    });
    app(AccountingReportController::class)->profitReport(new Request(['company_id' => $this->company->id]));

    expect($captured['revenue'])->toBe(10000.0)
        ->and($captured['cost'])->toBe(6000.0)
        ->and($captured['profit'])->toBe(4000.0)
        ->and($captured['sales_count'])->toBe(2);
});

it('génère chaque PDF sans erreur', function (string $method) {
    ($this->sell)('cash', 10);
    ($this->credit)(($this->sell)('mobile_money'));
    $response = app(AccountingReportController::class)->{$method}(new Request(['company_id' => $this->company->id]));

    expect($response->getContent())->toStartWith('%PDF');
})->with(['financialReport', 'salesJournal', 'purchasesJournal', 'vatReport', 'profitReport']);

it('affiche la page et le résumé TVA sans erreur, avoirs déduits', function () {
    ($this->sell)();
    ($this->credit)(($this->sell)());

    Livewire::test(AccountingReports::class)->assertOk()->assertSee('Mobile Money')->assertSee('1 avoir(s) déduit(s)');
    Livewire::test(VatSummaryWidget::class)->assertOk()->assertSee('1 800,00')->assertDontSee('5 400,00');
});

it('applique la remise globale à la ventilation du rapport e-MCeF', function () {
    $sale = ($this->sell)('cash', 10);
    Sale::withoutGlobalScopes()->whereKey($sale->id)->update(['emcef_status' => 'certified', 'type' => 'invoice']);

    $page = new App\Filament\Pages\EmcefReport();
    $page->selectedYear = now()->year;
    $page->selectedMonth = now()->month;
    $stats = $page->getMonthlyStats();
    $row = (array) $stats['vat_breakdown'][0];

    expect((float) $row['base_ht'])->toBe(9000.0)
        ->and((float) $row['vat_amount'])->toBe(1620.0)
        ->and((float) $stats['net_vat'])->toBe(1620.0);
});
