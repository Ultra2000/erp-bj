<?php

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\SaleResource\Pages\EditSale;
use App\Filament\Resources\SaleResource\Pages\ListSales;
use App\Http\Controllers\CashReportController;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosService;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

/*
 * Après un avoir : rapport de caisse, documents imprimés et fiche de la vente.
 *
 * Riz 4 000 F, huile 1 000 F, sans TVA. Fond de caisse : 20 000 F.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $this->makeUser = function (string $name): User {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['is_super_admin' => true])->save();
        $this->company->users()->syncWithoutDetaching([$user->id]);

        return $user;
    };
    $this->user = ($this->makeUser)('Awa');
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->first()
        ?? Warehouse::create(['company_id' => $this->company->id, 'code' => 'BTQ', 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);
    $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste', 'email' => 'grossiste@example.test']);
    $make = function (string $name, int $price) use ($supplier): Product {
        $product = Product::create([
            'company_id' => $this->company->id, 'name' => $name, 'supplier_id' => $supplier->id,
            'purchase_price' => $price / 2, 'purchase_price_ht' => $price / 2, 'price' => $price, 'sale_price_ht' => $price,
            'stock' => 100, 'min_stock' => 1, 'unit' => 'sac', 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'prices_include_vat' => false,
        ]);
        $this->warehouse->adjustStock($product->id, 100, 'initial', 'Stock de départ');

        return $product;
    };
    $this->rice = $make('Riz', 4000);
    $this->oil = $make('Huile', 1000);
    $this->mariam = Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam', 'email' => 'mariam@example.test']);
    $this->session = CashSession::openSession($this->company->id, $this->user->id, 20000);

    $this->sell = function (Product $product, int $quantity = 1, array $extra = []): Sale {
        $result = app(PosService::class)->recordSale(...array_merge([
            'companyId' => $this->company->id, 'session' => $this->session, 'paymentMethod' => 'cash', 'warehouse' => $this->warehouse,
            'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
        ], $extra));
        expect($result['success'])->toBeTrue();

        return Sale::withoutGlobalScopes()->latest('id')->first();
    };
    $this->credit = function (Sale $sale, ?CashSession $refundFrom = null): Sale {
        $data = $refundFrom ? ['refund_session_id' => $refundFrom->id] : [];
        Livewire::test(ListSales::class)->callTableAction('credit_note', $sale, $data)->assertHasNoTableActionErrors();
        $note = Sale::withoutGlobalScopes()->latest('id')->first();
        expect($note->type)->toBe('credit_note');

        return $note;
    };
    $this->report = function (?CashSession $session = null): array {
        $request = Request::create('/', 'GET', ['session_id' => ($session ?? $this->session)->id]);
        $request->headers->set('X-Company-Id', $this->company->id);

        return app(CashReportController::class)->getSessionReport($request)->getData(true);
    };
    $this->document = fn (string $view, Sale $sale): string => preg_replace('/\s+/u', ' ', strip_tags(preg_replace('#<style.*?</style>#s', '', View::make($view, [
        'sale' => $sale->fresh(['items.product', 'customer', 'warehouse', 'parent', 'payments']),
        'company' => $this->company, 'verificationUrl' => null, 'verificationCode' => null,
    ])->render())));
});

it('ne compte plus une vente annulée par un avoir dans le rapport de caisse', function () {
    ($this->sell)($this->rice);
    $credited = ($this->sell)($this->rice, 3);
    $unpaid = ($this->sell)($this->oil, 2, ['customerId' => $this->mariam->id, 'amountPaid' => 0]);
    expect(($this->report)()['summary'])->toMatchArray(['sales_count' => 3, 'total_sales' => 18000]);

    ($this->credit)($credited);
    ($this->credit)($unpaid);

    $report = ($this->report)();
    expect($report['summary'])->toMatchArray(['sales_count' => 1, 'total_sales' => 4000, 'average_sale' => 4000, 'cash_in_drawer' => 24000])
        ->and($report['payment_stats']['cash'])->toMatchArray(['count' => 1, 'total' => 4000])
        ->and($report['top_products'])->toBe([['name' => 'Riz', 'quantity' => 1, 'total' => 4000]])
        ->and(array_sum(array_column($report['sales_by_hour'], 'count')))->toBe(1)
        ->and(collect($report['sales'])->pluck('credited', 'id')->all())
        ->toEqual([$credited->id - 1 => false, $credited->id => true, $unpaid->id => true]);
});

it('garde la vente dans la caisse clôturée avant son avoir', function () {
    $sale = ($this->sell)($this->rice);
    $this->session->closeSession(24000);
    $this->travel(5)->minutes();
    $next = CashSession::openSession($this->company->id, $this->user->id, 20000);
    ($this->credit)($sale, $next);

    expect(($this->report)()['summary'])->toMatchArray(['sales_count' => 1, 'total_sales' => 4000])
        ->and(($this->report)()['top_products'])->toHaveCount(1)
        ->and(($this->report)($next)['summary'])->toMatchArray(['sales_count' => 0, 'total_sales' => -4000]);
});

it("garde la vente dans sa caisse quand une autre caisse rend l'argent", function () {
    $sale = ($this->sell)($this->rice);
    $other = CashSession::openSession($this->company->id, ($this->makeUser)('Koffi')->id, 20000);
    ($this->credit)($sale, $other);

    expect(($this->report)()['summary'])->toMatchArray(['sales_count' => 1, 'total_sales' => 4000])
        ->and(($this->report)($other)['summary'])->toMatchArray(['sales_count' => 0, 'total_sales' => -4000]);
});

it("ne compte plus une facture encaissée puis remboursée dans la même caisse", function () {
    $sale = ($this->sell)($this->rice, 1, ['customerId' => $this->mariam->id, 'amountPaid' => 0]);
    $this->session->closeSession(20000);
    $this->travel(5)->minutes();
    $next = CashSession::openSession($this->company->id, $this->user->id, 20000);
    Payment::create([
        'company_id' => $this->company->id, 'payable_type' => Sale::class, 'payable_id' => $sale->id, 'amount' => 4000,
        'payment_method' => 'cash', 'payment_date' => now(), 'account_number' => '531000', 'cash_session_id' => $next->id,
    ]);
    expect(($this->report)($next)['summary'])->toMatchArray(['sales_count' => 1, 'total_sales' => 4000]);

    ($this->credit)($sale->fresh(), $next);
    $report = ($this->report)($next);
    expect($report['summary'])->toMatchArray(['sales_count' => 0, 'total_sales' => 0])
        ->and($report['payment_stats']['cash'])->toMatchArray(['count' => 0, 'total' => 0]);
});

it('signale la vente annulée dans les exports du rapport', function () {
    ($this->sell)($this->rice);
    $sale = ($this->sell)($this->oil);
    ($this->credit)($sale);
    $query = "company_id={$this->company->id}";

    $data = null;
    View::composer('reports.cash-session', function ($view) use (&$data) {
        $data = $view->getData();
    });
    $this->actingAs($this->user->fresh())->get("/api/pos/report/{$this->session->id}/pdf?{$query}")->assertOk();
    expect($data['topProducts']->pluck('name')->all())->toBe(['Riz'])
        ->and($data['paymentStats']['cash']->count)->toBe(1)
        ->and(View::make('reports.cash-session', $data)->render())->toContain("{$sale->invoice_number} <em>(annulée par avoir)</em>")
        ->toContain('2 tickets, dont 1 annulé(s) par avoir');

    $csv = $this->get("/api/pos/report/{$this->session->id}/excel?{$query}")->assertOk()->streamedContent();
    expect($csv)->toContain("{$sale->invoice_number} (annulée par avoir)")->toContain('"Nombre de tickets";1');
});

it("n'imprime pas « annulée » sur l'avoir, mais sur la facture qu'il annule", function () {
    $sale = ($this->sell)($this->rice);
    $note = ($this->credit)($sale);

    $pdf = ($this->document)('sales.invoice-pdf', $note);
    expect(mb_strtoupper($pdf))->not->toContain('ANNULÉ')
        ->and($pdf)->toContain('Validé ')->toContain("CET AVOIR ANNULE LA FACTURE {$sale->invoice_number}")
        ->toContain('Remboursé au client 4 000 XOF')->not->toContain('Montant payé');

    expect(($this->document)('sales.invoice-pdf', $sale))->toContain('FACTURE ANNULÉE PAR AVOIR')->toContain('Montant payé');
    expect(($this->document)('sales.invoice', $note))->toContain('Validé ')->not->toContain('Payée');
    expect(($this->document)('prints.receipt', $note))->toContain('AVOIR')->toContain('Remboursé au client 4 000 FCFA')->not->toContain('RESTE À PAYER');
});

it("ne réclame rien sur l'avoir d'une vente à crédit", function () {
    $note = ($this->credit)(($this->sell)($this->oil, 1, ['customerId' => $this->mariam->id, 'amountPaid' => 0]));

    foreach (['sales.invoice-pdf', 'prints.receipt'] as $view) {
        expect(($this->document)($view, $note))->not->toContain('RESTE À PAYER')->not->toContain('Remboursé au client');
    }
});

it("n'imprime jamais l'adresse technique du client comptoir", function () {
    $walkIn = ($this->sell)($this->rice);
    $known = ($this->sell)($this->rice, 1, ['customerId' => $this->mariam->id]);
    expect($walkIn->customer->email)->toBe('walkin@pos.local');

    foreach (['sales.invoice-pdf', 'sales.invoice'] as $view) {
        expect(($this->document)($view, $walkIn))->toContain('Client comptoir')->not->toContain('walkin@')
            ->and(($this->document)($view, $known))->toContain('mariam@example.test');
    }
});

it('affiche la TVA réelle de chaque article', function () {
    $sale = ($this->sell)($this->rice);
    $rate = fn (Sale $sale) => array_values(Livewire::test(EditSale::class, ['record' => $sale->id, 'tenant' => $this->company->slug])->get('data.items'))[0]['vat_rate'];
    expect((string) $rate($sale))->toBe('0');

    $this->rice->update(['vat_rate_sale' => 5.5, 'vat_rate_purchase' => 7]);
    $page = Livewire::test(EditProduct::class, ['record' => $this->rice->id]);
    expect((string) $page->get('data.vat_rate_sale'))->toBe('5.5')
        ->and($page->html())->toMatch('/<option\s+value="5.5"/')->toMatch('/<option\s+value="7"/');
    $page->call('save')->assertHasNoFormErrors();
    expect((float) $this->rice->fresh()->vat_rate_sale)->toBe(5.5)
        ->and((float) $this->rice->fresh()->vat_rate_purchase)->toBe(7.0);
});

it('propose les taux sans les arrondir, plus le taux déjà enregistré', function () {
    expect(array_map('strval', array_keys(Product::getCommonVatRates('0.00'))))->toBe(['20', '18', '10', '5.5', '0'])
        ->and(Product::getCommonVatRates('7.50'))->toHaveKey('7.5', '7,5%');

    $this->company->forceFill(['emcef_enabled' => true]);
    expect(array_map('strval', array_keys(Product::getCommonVatRates('18.00'))))->toBe(['18', '0']);
});
