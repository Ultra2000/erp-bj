<?php

use App\Filament\Pages\CreancesClients;
use App\Filament\Resources\SaleResource\Pages\EditSale;
use App\Filament\Resources\SaleResource\Pages\ListSales;
use App\Filament\Resources\SaleResource\Pages\ViewSale;
use App\Filament\Resources\SaleResource\RelationManagers\PaymentsRelationManager;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosService;
use App\Support\SalePayment;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\PdfText;

/*
 * Vente à crédit, encaissement et créances.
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

    // Vente à la caisse au nom de Mariam, qui verse $paid
    $this->onCredit = fn (int $paid = 0, int $quantity = 1): Sale => ($this->sell)($this->rice, $quantity, ['customerId' => $this->mariam->id, 'amountPaid' => (float) $paid]);
    $this->collect = fn (Sale $sale, int $amount, string $method = 'cash', ?CashSession $till = null): array => app(PosService::class)->payInvoice($this->company->id, $till ?? $this->session, $sale->id, $amount, $method);
    $this->creditNote = function (Sale $sale): Sale {
        Livewire::test(ListSales::class)->callTableAction('credit_note', $sale)->assertHasNoTableActionErrors();

        return Sale::withoutGlobalScopes()->latest('id')->first();
    };
    $this->payment = fn (array $data = []): array => $data + ['amount' => 1000, 'payment_method' => 'cash', 'payment_date' => now()->toDateString(), 'cash_session_id' => null];
    $this->expected = fn (?CashSession $till = null): int => (int) ($till ?? $this->session)->fresh()->recalculate()->expected_amount;
    $this->receipt = fn (Payment $payment): string => PdfText::of($this->get(route('payments.receipt', $payment))->assertOk()->getContent());

    // Employé avec ces droits, attaché à ces entrepôts, puis connecté
    $this->loginAs = function (array $rights, array $warehouses): User {
        $role = Role::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Rôle', 'slug' => 'role-' . Str::random(6)]);
        foreach ($rights as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => Str::before($slug, '.'), 'action' => 'view'])->id);
        }
        $user = User::factory()->create();
        $this->company->users()->attach($user->id);
        $user->roles()->attach($role->id, ['company_id' => $this->company->id]);
        $user->warehouses()->attach(array_map(fn (Warehouse $w) => $w->id, $warehouses));
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->fresh());
        Filament::setTenant($this->company);

        return $user;
    };
});

it('ne propose plus de paiement sur une facture annulée ni sur un avoir', function () {
    $sale = ($this->onCredit)();
    $note = ($this->creditNote)($sale);

    foreach ([$sale, $note] as $document) {
        Livewire::test(ViewSale::class, ['record' => $document->id])->assertActionHidden('add_payment');
        Livewire::test(ListSales::class)->assertTableActionHidden('add_payment', $document);
        expect(fn () => SalePayment::record($document->fresh(), ($this->payment)()))->toThrow(DomainException::class);
    }

    expect($sale->fresh()->payment_status)->toBe('cancelled')
        ->and(Payment::count())->toBe(0)
        ->and(Livewire::test(CreancesClients::class)->instance()->getDebtSummary()['total'])->toBe(0.0);
});

it('affiche « Annulé » et rien à payer sur la fiche d\'une facture annulée', function () {
    $sale = ($this->onCredit)(1000);
    ($this->creditNote)($sale);

    $page = Livewire::test(ViewSale::class, ['record' => $sale->id])->assertSee('Annulé')->assertDontSee('Non payé');
    expect(preg_replace('/\s+/u', ' ', strip_tags($page->html())))->toMatch('/Reste à payer 0 /u');
});

it('refuse un montant négatif, trop grand, une date future ou un mode inconnu', function (array $wrong, string $field) {
    $sale = ($this->onCredit)();

    Livewire::test(ListSales::class)->callTableAction('add_payment', $sale, ($this->payment)($wrong))->assertHasTableActionErrors([$field]);
    Livewire::test(ViewSale::class, ['record' => $sale->id])->callAction('add_payment', ($this->payment)($wrong))->assertHasActionErrors([$field]);

    expect($sale->payments()->count())->toBe(0)->and($sale->fresh()->amount_paid)->toBe(0);
})->with([
    'négatif' => [['amount' => -500], 'amount'],
    'zéro' => [['amount' => 0], 'amount'],
    'plus que la dette' => [['amount' => 4001], 'amount'],
    'date future' => [['payment_date' => '2090-01-01'], 'payment_date'],
    'mode inconnu' => [['payment_method' => 'troc'], 'payment_method'],
    'épargne vide' => [['payment_method' => 'savings'], 'payment_method'],
]);

it('n\'encaisse pas deux fois la même facture', function () {
    $sale = ($this->onCredit)();
    $stale = $sale->fresh();
    SalePayment::record($sale, ($this->payment)(['amount' => 4000]));

    expect(fn () => SalePayment::record($stale, ($this->payment)(['amount' => 4000])))->toThrow(DomainException::class)
        ->and($sale->payments()->count())->toBe(1);
});

it('réserve l\'enregistrement d\'un paiement à ceux qui encaissent ou modifient les ventes', function (array $rights, bool $allowed) {
    $sale = ($this->onCredit)();
    ($this->loginAs)($rights, [$this->warehouse]);

    $list = Livewire::test(ListSales::class);
    $view = Livewire::test(ViewSale::class, ['record' => $sale->id]);
    if ($allowed) {
        $list->assertTableActionVisible('add_payment', $sale);
        $view->assertActionVisible('add_payment');
    } else {
        $list->assertTableActionHidden('add_payment', $sale);
        $view->assertActionHidden('add_payment');
        // Même en envoyant la demande sans le bouton
        $view->call('mountAction', 'add_payment')->set('mountedActionsData.0', ($this->payment)())->call('callMountedAction');
        expect($sale->payments()->count())->toBe(0);
    }
})->with([
    'voir les ventes' => [['sales.view'], false],
    'vendeur sans encaissement' => [['sales.view', 'sales.create', 'pos.sell'], false],
    'encaisser' => [['sales.view', 'pos.collect'], true],
    'modifier des ventes' => [['sales.view', 'sales.edit'], true],
]);

it('ajoute les espèces reçues depuis Ventes à la caisse choisie', function () {
    $sale = ($this->onCredit)();

    Livewire::test(ListSales::class)->mountTableAction('add_payment', $sale)
        ->assertTableActionDataSet(['amount' => 4000, 'payment_method' => 'cash', 'cash_session_id' => $this->session->id])
        ->setTableActionData(['amount' => 1500])->callMountedTableAction()->assertHasNoTableActionErrors();

    expect(($this->expected)())->toBe(21500)
        ->and($sale->fresh()->payment_status)->toBe('partial')
        ->and($sale->fresh()->remaining_amount)->toBe(2500.0);
});

it('ne compte dans aucune caisse un paiement reçu ailleurs, ni un virement', function () {
    $sale = ($this->onCredit)();
    $this->travel(2)->hours();

    SalePayment::record($sale, ($this->payment)());
    SalePayment::record($sale, ($this->payment)(['payment_method' => 'transfer', 'cash_session_id' => $this->session->id]));

    expect($sale->fresh()->amount_paid)->toBe(2000)
        ->and($sale->payments()->whereNotNull('cash_session_id')->count())->toBe(0)
        ->and(($this->expected)())->toBe(20000);
});

it('ne change pas l\'écart d\'une caisse clôturée quand la dette est réglée ensuite', function () {
    $sale = ($this->onCredit)();
    $this->session->closeSession(20000);
    $this->travel(1)->days();
    SalePayment::record($sale, ($this->payment)(['amount' => 4000]));

    expect(($this->expected)())->toBe(20000)->and((int) $this->session->fresh()->difference)->toBe(0);
});

it('refuse une caisse fermée entre-temps', function () {
    $sale = ($this->onCredit)();
    $this->session->closeSession(20000);

    expect(fn () => SalePayment::record($sale, ($this->payment)(['cash_session_id' => $this->session->id])))->toThrow(DomainException::class)
        ->and($sale->payments()->count())->toBe(0);
});

it('propose Mobile Money et l\'épargne partout, avec leur nom sur les documents', function () {
    $sale = ($this->onCredit)();
    $this->mariam->deposit(3000);

    Livewire::test(ViewSale::class, ['record' => $sale->id])->callAction('add_payment', ($this->payment)(['payment_method' => 'savings']))->assertHasNoActionErrors();
    Livewire::test(ViewSale::class, ['record' => $sale->id])->callAction('add_payment', ($this->payment)(['payment_method' => 'mobile']))->assertHasNoActionErrors()
        ->assertSee('Mobile Money')->assertSee('Épargne');

    expect($this->mariam->fresh()->savings_balance)->toBe(2000)
        ->and(($this->receipt)($sale->payments()->where('payment_method', 'mobile')->first()))->toContain('Mode : Mobile Money')
        ->and($sale->fresh()->payment_label)->toBe('Épargne + Mobile Money');
});

it('rend l\'épargne et corrige la caisse quand un paiement est supprimé', function () {
    $sale = ($this->onCredit)();
    $this->mariam->deposit(5000);
    ($this->collect)($sale, 1000, 'savings');
    ($this->collect)($sale, 2000);
    expect(($this->expected)())->toBe(22000)->and($this->mariam->fresh()->savings_balance)->toBe(4000);

    $tab = fn () => Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $sale->fresh(), 'pageClass' => EditSale::class]);
    $tab()->callTableAction('delete', $sale->payments()->where('payment_method', 'savings')->first());
    expect($this->mariam->fresh()->savings_balance)->toBe(5000)->and($sale->fresh()->amount_paid)->toBe(2000);

    $tab()->callTableAction('delete', $sale->payments()->first());
    expect(($this->expected)())->toBe(20000)
        ->and($sale->fresh()->payment_status)->toBe('unpaid')
        ->and($sale->payments()->count())->toBe(0);

    // Épargne déjà rendue : un avoir ne la rend pas une deuxième fois
    ($this->creditNote)($sale);
    expect($this->mariam->fresh()->savings_balance)->toBe(5000);
});

it('ne supprime pas un paiement reçu par une caisse clôturée ou déjà remboursé', function () {
    $closed = ($this->onCredit)(1000);
    $credited = ($this->onCredit)(1000);
    ($this->creditNote)($credited);
    $this->session->closeSession(21000);

    foreach ([$closed, $credited] as $sale) {
        $payment = $sale->payments()->first();
        Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $sale->fresh(), 'pageClass' => EditSale::class])->assertTableActionDisabled('delete', $payment);
        expect(fn () => SalePayment::remove($payment))->toThrow(DomainException::class);
    }
});

it('ne laisse changer ni le montant ni le mode d\'un paiement enregistré', function () {
    $sale = ($this->onCredit)(1000);
    $payment = $sale->payments()->first();

    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $sale->fresh(), 'pageClass' => EditSale::class])
        ->callTableAction('edit', $payment, ['reference' => 'REF-1', 'amount' => 9, 'payment_method' => 'check'])->assertHasNoTableActionErrors();

    expect($payment->fresh()->only('reference', 'payment_method'))->toBe(['reference' => 'REF-1', 'payment_method' => 'cash'])
        ->and((int) $payment->fresh()->amount)->toBe(1000);
});

it('imprime un reçu juste : AIB, heure, et situation après ce paiement', function () {
    $this->travelTo('2026-12-10 13:20:00');
    $sale = ($this->onCredit)();
    $sale->forceFill(['aib_rate' => 'A', 'aib_amount' => 40])->saveQuietly();
    ($this->collect)($sale, 1000);
    $this->travelTo('2026-12-12 09:05:00');
    ($this->collect)($sale, 3000);
    [$first, $second] = $sale->payments()->orderBy('id')->get()->all();

    expect(($this->receipt)($first))->toContain('Heure : 14:20', '10/12/2026', 'Net à payer 4 040', 'Total payé après ce paiement 1 000', 'Reste à payer 3 040')->not->toContain('SOLDÉ')
        ->and(($this->receipt)($second))->toContain('Heure : 10:05', 'Total payé après ce paiement 4 000', 'Reste à payer 40')->not->toContain('SOLDÉ');

    ($this->collect)($sale, 40);
    expect(($this->receipt)($sale->payments()->latest('id')->first()))->toContain('SOLDÉ');
});

it('n\'invente pas l\'heure d\'un paiement saisi un autre jour', function () {
    $sale = ($this->onCredit)();
    $payment = SalePayment::record($sale, ($this->payment)(['payment_date' => now()->subDays(3)->toDateString()]));

    expect(($this->receipt)($payment))->not->toContain('Heure');
});

it('écrit « À crédit » sur le ticket quand rien n\'est payé, puis tous les moyens utilisés', function () {
    $ticket = fn (Sale $sale): string => preg_replace('/\s+/u', ' ', strip_tags($this->get(route('sales.receipt', $sale->id))->assertOk()->getContent()));
    $sale = ($this->onCredit)();

    expect($ticket($sale))->toContain('Mode de paiement À crédit')
        ->and($sale->payment_method)->toBe('credit');

    ($this->collect)($sale, 1000);
    expect($ticket($sale))->toContain('Mode de paiement Espèces');

    ($this->collect)($sale, 3000, 'transfer');
    expect($ticket($sale))->toContain('Mode de paiement Espèces + Virement')
        ->and($sale->fresh()->payment_method)->toBe('cash');
});

it('écrit « À crédit » aussi pour une vente faite avant cette version', function () {
    $sale = ($this->onCredit)();
    $sale->forceFill(['payment_method' => 'cash'])->saveQuietly();

    expect($sale->fresh()->payment_label)->toBe('À crédit')
        ->and(($this->expected)())->toBe(20000);
});

it('montre la vente à crédit dans le rapport de caisse', function () {
    ($this->onCredit)();

    $report = $this->getJson("/api/pos/report?session_id={$this->session->id}", ['X-Company-Id' => (string) $this->company->id])->assertOk();
    expect($report->json('sales.0.payment_label'))->toBe('À crédit');
});

it('affiche la date et l\'ancienneté des factures dans Créances, à l\'heure du Bénin', function () {
    $this->travelTo('2026-12-10 23:40:00'); // 11/12 à 00 h 40 au Bénin
    $sale = ($this->onCredit)();
    $this->travelTo('2026-12-13 10:00:00');

    Livewire::test(CreancesClients::class)
        ->assertTableColumnExists('created_at')->assertTableColumnExists('age')
        ->assertTableColumnFormattedStateSet('created_at', '11/12/2026', $sale)
        ->assertTableColumnStateSet('age', '2 jours', $sale);

    expect(CreancesClients::debtorsForCompany($this->company->id)[0])->toMatchArray(['oldest_date' => '11/12/2026', 'days' => 2])
        ->and(CreancesClients::unpaidSalesForCustomer($this->mariam->id)->first()['days'])->toBe(2);
});

it('trouve toutes les factures non payées avec le filtre', function () {
    $till = ($this->onCredit)();
    $partial = ($this->onCredit)(1000);
    $office = ($this->onCredit)();
    $office->forceFill(['payment_status' => 'pending'])->saveQuietly(); // état d'une vente créée depuis « Ventes »

    foreach ([CreancesClients::class, ListSales::class] as $page) {
        Livewire::test($page)->filterTable('payment_status', 'unpaid')->loadTable()
            ->assertCanSeeTableRecords([$till, $office])->assertCanNotSeeTableRecords([$partial]);
    }
});

it('ne montre à un employé que les créances de ses entrepôts', function () {
    ($this->onCredit)();
    $other = Warehouse::create(['company_id' => $this->company->id, 'code' => 'DEP', 'name' => 'Dépôt', 'type' => 'store', 'is_active' => true]);
    $total = fn () => Livewire::test(CreancesClients::class)->instance()->getDebtSummary()['total'];
    expect($total())->toBe(4000.0);

    ($this->loginAs)(['sales.view', 'reports.view'], [$other]);
    expect($total())->toBe(0.0)
        ->and(CreancesClients::getNavigationBadge())->toBeNull()
        ->and(CreancesClients::unpaidSalesForCustomer($this->mariam->id))->toHaveCount(0);

    ($this->loginAs)(['sales.view', 'reports.view'], [$this->warehouse]);
    expect($total())->toBe(4000.0);

    // Le PDF passe hors du panneau : pas d'entreprise courante
    Filament::setTenant(null);
    expect(PdfText::of($this->get(route('reports.receivables.pdf', ['company' => $this->company->id]))->assertOk()->getContent()))->toContain('Mariam', '4 000');
});

it('trouve une facture par le téléphone du client', function () {
    $this->mariam->update(['phone' => '01 97 11 22 33']);
    $sale = ($this->onCredit)();
    $find = fn (string $search) => array_column(app(PosService::class)->searchUnpaidInvoices($this->company->id, $search), 'invoice_number');

    expect($find('0197112233'))->toBe([$sale->invoice_number])
        ->and($find('97 11 22'))->toBe([$sale->invoice_number])
        ->and($find('Mariam'))->toBe([$sale->invoice_number])
        ->and($find($sale->invoice_number))->toBe([$sale->invoice_number])
        ->and($find('0166000000'))->toBe([]);
});

it('encaisse au bon jour après minuit', function () {
    $this->travelTo('2026-12-10 23:40:00');
    $sale = ($this->onCredit)();
    ($this->collect)($sale, 1000);

    expect($sale->payments()->first()->payment_date->toDateString())->toBe('2026-12-11');
});

it('dit dans la fenêtre de la caisse si c\'est une vente, un crédit ou un paiement reçu', function () {
    $pos = app(PosService::class);
    $sell = fn (array $extra) => $pos->recordSale(...array_merge([
        'companyId' => $this->company->id, 'session' => $this->session, 'paymentMethod' => 'cash', 'warehouse' => $this->warehouse,
        'items' => [['product_id' => $this->rice->id, 'quantity' => 1]],
    ], $extra));

    // Vente payée au comptoir : ni nom de client technique, ni reste
    expect($sell([]))->toMatchArray(['customer_name' => null, 'amount_paid' => 4000.0, 'remaining' => 0.0]);

    // Vente entièrement à crédit : la fenêtre a de quoi montrer la dette
    $credit = $sell(['customerId' => $this->mariam->id, 'amountPaid' => 0.0]);
    expect($credit)->toMatchArray(['customer_name' => 'Mariam', 'payment_status' => 'unpaid', 'amount_paid' => 0.0, 'remaining' => 4000.0]);

    // Acompte puis solde : la somme reçue, le total payé et le reste
    $sale = Sale::withoutGlobalScopes()->find($credit['sale_id']);
    expect(($this->collect)($sale, 1500))->toMatchArray(['customer_name' => 'Mariam', 'collected' => 1500.0, 'amount_paid' => 1500.0, 'remaining' => 2500.0])
        ->and(($this->collect)($sale->fresh(), 2500))->toMatchArray(['collected' => 2500.0, 'amount_paid' => 4000.0, 'payment_status' => 'paid', 'remaining' => 0.0]);

    // Les textes de la fenêtre changent selon l'opération
    $html = Livewire::test(App\Filament\Pages\Cashier\CashRegisterPage::class)->html();
    expect($html)->toContain('x-text="successTitle"')
        ->toContain("if (this.lastIsPayment) return 'Paiement enregistré';")
        ->toContain("this.lastIsCredit ? 'Vente à crédit enregistrée' : 'Vente enregistrée'")
        ->toContain('Montant reçu')->toContain('0 F encaissé — reste à payer')->toContain('La facture est soldée')
        ->not->toContain('Vente Enregistrée!');
});
