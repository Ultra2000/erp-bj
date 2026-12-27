<?php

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
use Livewire\Livewire;

/*
 * Un avoir rend l'argent au client : la caisse ouverte qui rembourse doit
 * attendre d'autant moins, et une caisse clôturée ne doit jamais bouger.
 *
 * Produit de référence : 4 000 F sans TVA. Fond de caisse : 20 000 F.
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
    $this->product = Product::create([
        'company_id' => $this->company->id, 'name' => 'Riz', 'supplier_id' => $supplier->id,
        'purchase_price' => 3200, 'purchase_price_ht' => 3200, 'price' => 4000, 'sale_price_ht' => 4000,
        'stock' => 100, 'min_stock' => 1, 'unit' => 'sac', 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'prices_include_vat' => false,
    ]);
    $this->warehouse->adjustStock($this->product->id, 100, 'initial', 'Stock de départ');
    $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam', 'email' => 'mariam@example.test']);

    $this->open = fn (?User $user = null, float $amount = 20000): CashSession => CashSession::openSession($this->company->id, ($user ?? $this->user)->id, $amount);

    $this->sell = function (CashSession $session, string $method = 'cash', array $extra = []): Sale {
        $result = app(PosService::class)->recordSale(...array_merge([
            'companyId' => $this->company->id, 'session' => $session, 'paymentMethod' => $method, 'warehouse' => $this->warehouse,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ], $extra));
        expect($result['success'])->toBeTrue();

        return Sale::withoutGlobalScopes()->latest('id')->first();
    };

    $this->credit = function (Sale $sale, array $data = []): Sale {
        Livewire::test(ListSales::class)->callTableAction('credit_note', $sale, $data)->assertHasNoTableActionErrors();
        $note = Sale::withoutGlobalScopes()->latest('id')->first();
        expect($note->type)->toBe('credit_note')->and($note->payment_status)->toBe('cancelled');

        return $note;
    };

    $this->expected = fn (CashSession $session): float => (float) $session->fresh()->recalculate()->expected_amount;
});

it("retire de la caisse l'argent rendu par un avoir", function () {
    $session = ($this->open)();
    ($this->sell)($session);
    $sale = ($this->sell)($session);
    expect(($this->expected)($session))->toBe(28000.0);

    $note = ($this->credit)($sale);

    expect(($this->expected)($session))->toBe(24000.0)
        ->and((float) $session->fresh()->total_sales)->toBe(4000.0)
        ->and((float) Payment::where('payable_id', $note->id)->sum('amount'))->toBe(-4000.0)
        ->and($sale->fresh()->payment_status)->toBe('cancelled');

    $session->fresh()->closeSession(24000);
    expect((float) $session->fresh()->difference)->toBe(0.0);
});

it("prend l'argent dans la caisse du jour, sans toucher à celle clôturée la veille", function () {
    $yesterday = ($this->open)();
    $sale = ($this->sell)($yesterday);
    $yesterday->fresh()->closeSession(24000);

    $today = ($this->open)();
    ($this->credit)($sale);

    expect(($this->expected)($today))->toBe(16000.0)
        ->and(($this->expected)($yesterday))->toBe(24000.0)
        ->and((float) $yesterday->fresh()->difference)->toBe(0.0);
});

it('laisse choisir la caisse qui rembourse', function () {
    $mine = ($this->open)();
    $other = ($this->open)(($this->makeUser)('Koffi'));
    $sale = ($this->sell)($mine);

    ($this->credit)($sale, ['refund_session_id' => $other->id]);

    expect(($this->expected)($mine))->toBe(24000.0)->and(($this->expected)($other))->toBe(16000.0);
});

it("accepte un avoir sans caisse ouverte et refuse une caisse d'une autre entreprise", function () {
    $session = ($this->open)();
    $sale = ($this->sell)($session);
    $session->fresh()->closeSession(24000);

    $foreign = Company::create(['name' => 'Autre', 'slug' => 'autre', 'currency' => 'XOF', 'is_active' => true]);
    $foreignSession = CashSession::withoutGlobalScopes()->create(['company_id' => $foreign->id, 'user_id' => $this->user->id, 'opening_amount' => 500, 'opened_at' => now(), 'status' => 'open']);
    Livewire::test(ListSales::class)->callTableAction('credit_note', $sale, ['refund_session_id' => $foreignSession->id]);
    expect((float) $foreignSession->fresh()->recalculate()->expected_amount)->toBe(500.0);

    if (! $sale->creditNotes()->exists()) {
        ($this->credit)($sale);
    }
    expect(($this->expected)($session))->toBe(24000.0);
});

it('ne rend en espèces que ce qui a été payé en espèces', function (string $method, array $extra, float $before, float $after) {
    $session = ($this->open)();
    if (isset($extra['savingsAmount'])) {
        $this->customer->deposit($extra['savingsAmount'], ['payment_method' => 'cash']);
    }
    $sale = ($this->sell)($session, $method, $extra + ['customerId' => $this->customer->id]);
    expect(($this->expected)($session))->toBe($before);

    ($this->credit)($sale);
    expect(($this->expected)($session))->toBe($after);
    $fresh = $session->fresh();
    expect((float) $fresh->total_card)->toBe(0.0)->and((float) $fresh->total_mobile)->toBe(0.0)
        ->and((float) $fresh->total_other)->toBe(0.0)->and((float) $fresh->total_sales)->toBe(0.0);
})->with([
    'mobile money' => ['mobile', [], 20000.0, 20000.0],
    'mixte' => ['mixed', ['paymentDetails' => ['cash' => 1500, 'card' => 0, 'mobile' => 2500]], 21500.0, 20000.0],
    'mixte avec monnaie rendue' => ['mixed', ['paymentDetails' => ['cash' => 2000, 'card' => 0, 'mobile' => 2500]], 21500.0, 20000.0],
    'acompte de 1 000' => ['cash', ['amountPaid' => 1000.0], 21000.0, 20000.0],
    'crédit total' => ['cash', ['amountPaid' => 0.0], 20000.0, 20000.0],
    'épargne 3 000 + espèces 1 000' => ['cash', ['savingsAmount' => 3000], 21000.0, 20000.0],
    'tout en épargne' => ['cash', ['savingsAmount' => 4000], 20000.0, 20000.0],
]);

it('ne modifie pas une caisse clôturée quand la facture est réglée plus tard', function () {
    $first = ($this->open)();
    $sale = ($this->sell)($first, 'cash', ['amountPaid' => 1000.0, 'customerId' => $this->customer->id]);
    $first->fresh()->closeSession(21000);

    $second = ($this->open)(null, 0);
    app(PosService::class)->payInvoice($this->company->id, $second, $sale->id, 3000, 'cash');

    expect(($this->expected)($first))->toBe(21000.0)->and(($this->expected)($second))->toBe(3000.0);

    // L'avoir rend la totalité, depuis la caisse ouverte
    ($this->credit)($sale->fresh());
    expect(($this->expected)($second))->toBe(-1000.0)->and(($this->expected)($first))->toBe(21000.0);
});

it('corrige les anciens avoirs enregistrés comme une vente de la caisse', function () {
    $session = ($this->open)();
    $sale = ($this->sell)($session);
    $note = ($this->credit)($sale);
    Payment::where('payable_id', $note->id)->where('payable_type', Sale::class)->delete();
    Sale::withoutGlobalScopes()->whereKey($note->id)->update(['cash_session_id' => $session->id]);
    // Clôture faite avec l'ancien calcul : faux manque de 8 000
    CashSession::whereKey($session->id)->update(['status' => 'closed', 'closed_at' => now()->addMinute(), 'closing_amount' => 20000, 'expected_amount' => 28000, 'difference' => -8000]);

    expect(($this->expected)($session))->toBe(20000.0)
        ->and((float) $session->fresh()->difference)->toBe(0.0)
        ->and((float) $session->fresh()->total_sales)->toBe(0.0);

    // Avoir fait après la clôture : la caisse clôturée garde son montant
    CashSession::whereKey($session->id)->update(['closed_at' => now()->subHour(), 'closing_amount' => 24000]);
    expect(($this->expected)($session))->toBe(24000.0);
});

it('garde les calculs des ventes sans paiement détaillé', function () {
    $session = ($this->open)();
    $sale = ($this->sell)($session);
    Payment::where('payable_id', $sale->id)->toBase()->delete();
    expect(($this->expected)($session))->toBe(24000.0);
});

it("retire de la caisse une vente annulée, sans toucher à une caisse clôturée", function (string $method, float $paid) {
    $details = $method === 'mixed' ? ['paymentDetails' => ['cash' => 1500, 'card' => 0, 'mobile' => 2500]] : [];
    $session = ($this->open)();
    ($this->sell)($session);
    $sale = ($this->sell)($session, $method, $details);
    expect(($this->expected)($session))->toBe(24000.0 + $paid);

    // Caisse encore ouverte : la vente en sort
    app(PosService::class)->cancelSale($this->company->id, $sale->id);
    expect(($this->expected)($session))->toBe(24000.0)
        ->and((int) $session->fresh()->sales_count)->toBe(1)
        ->and((float) $session->fresh()->total_sales)->toBe(4000.0)
        ->and($session->fresh()->getCollectionPayments())->toHaveCount(0);

    // Caisse clôturée : elle ne bouge plus, l'argent sort de la caisse ouverte
    $late = ($this->sell)($session, $method, $details);
    $session->fresh()->closeSession(24000 + $paid);
    $next = ($this->open)();
    $this->travel(5)->minutes();
    Livewire::test(\App\Filament\Caisse\Pages\SalesHistory::class)->call('cancelSale', $late->id);

    expect($late->fresh()->status)->toBe('cancelled')
        ->and(($this->expected)($session))->toBe(24000.0 + $paid)
        ->and((float) $session->fresh()->difference)->toBe(0.0)
        ->and(($this->expected)($next))->toBe(20000.0 - $paid);
})->with(['espèces' => ['cash', 4000.0], 'mixte' => ['mixed', 1500.0]]);

it('affiche les remboursements dans les rapports de caisse', function () {
    $session = ($this->open)();
    ($this->sell)($session);
    $note = ($this->credit)(($this->sell)($session));
    $session->fresh()->closeSession(24000);
    $request = Request::create('/', 'GET', ['company_id' => $this->company->id, 'session_id' => $session->id]);
    $request->headers->set('X-Company-Id', (string) $this->company->id);

    $captured = null;
    view()->composer('reports.cash-session', function ($view) use (&$captured) {
        $captured = $view->getData();
    });
    $pdf = app(CashReportController::class)->exportPdf($request, $session->id);
    expect($pdf->getContent())->toStartWith('%PDF')
        ->and($captured['sales'])->toHaveCount(2)
        ->and((float) $captured['paymentStats']->get('cash')->total)->toBe(4000.0);

    $html = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', view('reports.cash-session', $captured)->render()))));
    expect($html)->toContain('Rendu aux clients (avoirs)')->toContain($note->invoice_number)->toContain('= Attendu en caisse 24 000 FCFA');

    ob_start();
    app(CashReportController::class)->exportExcel($request, $session->id)->sendContent();
    expect(ob_get_clean())->toContain('REMBOURSEMENTS (AVOIRS)')->toContain($note->invoice_number);

    expect(view('filament.pages.cashier.session-details', ['session' => $session->fresh()])->render())->toContain('Rendu aux clients (avoirs)');
});

it("nomme les avoirs et les factures encaissées dans l'export, hors du panneau d'administration", function () {
    $first = ($this->open)();
    $unpaid = ($this->sell)($first, 'cash', ['amountPaid' => 0.0, 'customerId' => $this->customer->id]);
    $sale = ($this->sell)($first);
    $first->fresh()->closeSession(24000);

    $session = ($this->open)();
    app(PosService::class)->payInvoice($this->company->id, $session, $unpaid->id, 4000, 'cash');
    $note = ($this->credit)($sale);
    $session->fresh()->closeSession(20000);

    // Le vrai export : pas de contexte Filament, utilisateur sans droits globaux
    $this->user->forceFill(['is_super_admin' => false])->save();
    Filament::setTenant(null);
    $url = "/api/pos/report/{$session->id}/excel?company_id={$this->company->id}";
    $csv = $this->actingAs($this->user->fresh())->get($url)->assertOk()->streamedContent();

    expect($csv)->toContain($note->invoice_number.';')->toContain($unpaid->invoice_number.';Mariam');
});
