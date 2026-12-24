<?php

use App\Http\Middleware\EnsureCompanyAccess;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Inventory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Quote;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosService;
use Illuminate\Support\Facades\Route;

/*
 * Hors du panneau Filament, rien ne filtre par entreprise : un utilisateur de A ne doit
 * rien obtenir de B en changeant un numéro dans l'adresse, un paramètre ou l'en-tête.
 */
beforeEach(function () {
    // Pas de police téléchargée ni enregistrée dans storage/fonts pendant les tests
    config(['dompdf.options.enable_remote' => false]);

    [$this->a, $this->b] = collect(['A', 'B'])->map(fn ($n) => Company::create(['name' => "Boutique {$n}", 'slug' => "boutique-{$n}", 'currency' => 'XOF', 'is_active' => true]))->all();

    $this->adminOf = function (Company $company): User {
        $user = User::factory()->create();
        $company->users()->attach($user->id);
        $user->roles()->attach(Role::withoutGlobalScopes()->where('company_id', $company->id)->where('slug', 'admin')->sole()->id, ['company_id' => $company->id]);

        return $user;
    };
    $this->userA = ($this->adminOf)($this->a);
    $this->userB = ($this->adminOf)($this->b);
    $this->super = User::factory()->create();
    $this->super->forceFill(['is_super_admin' => true])->save();

    // Les documents appartiennent à B
    $id = ['company_id' => $this->b->id];
    $this->warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $this->b->id)->first();
    $supplier = Supplier::create($id + ['name' => 'Grossiste', 'email' => 'grossiste@example.test']);
    $this->customer = Customer::create($id + ['name' => 'Mariam', 'email' => 'mariam@example.test']);
    $this->product = Product::create($id + [
        'name' => 'Riz', 'code' => 'RIZ-B', 'supplier_id' => $supplier->id, 'purchase_price' => 3200, 'purchase_price_ht' => 3200, 'price' => 4000, 'sale_price_ht' => 4000,
        'stock' => 100, 'min_stock' => 1, 'unit' => 'sac', 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'prices_include_vat' => false,
    ]);
    $this->warehouse->adjustStock($this->product->id, 100, 'initial', 'Départ');
    $this->session = CashSession::openSession($this->b->id, $this->userB->id, 1000);

    $this->actingAs($this->userB);
    $result = app(PosService::class)->recordSale(companyId: $this->b->id, session: $this->session, items: [['product_id' => $this->product->id, 'quantity' => 1]], warehouse: $this->warehouse);
    expect($result['success'])->toBeTrue();
    $this->sale = Sale::withoutGlobalScopes()->where('company_id', $this->b->id)->sole();

    $this->status = fn (User $user, string $url, array $headers = []): int => $this->actingAs($user->fresh())->get($url, $headers)->baseResponse->getStatusCode();
    $this->reports = fn (): array => collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'reports/'))->map(fn ($r) => $r->getName())->values()->all();
});

it('refuse chaque rapport d’une autre entreprise et garde les siens', function () {
    $names = ($this->reports)();
    expect(count($names))->toBeGreaterThanOrEqual(18);

    foreach ($names as $name) {
        // {companyId?}, {company?}, {customer} ou ?company= selon le rapport
        $param = Route::getRoutes()->getByName($name)->parameterNames()[0] ?? 'company';
        $url = route($name, [$param => $param === 'customer' ? $this->customer->id : $this->b->id]);

        expect(($this->status)($this->userA, $url))->toBe(403, "{$name} ouvert à une autre entreprise");
        if ($name === 'reports.stock-movements') {
            continue; // Sa vue n'existe pas encore : le rapport ne s'ouvre pour personne
        }

        expect(($this->status)($this->userB, $url))->toBe(200, "{$name} fermé à sa propre entreprise")
            ->and(($this->status)($this->super, $url))->toBe(200, "{$name} fermé au super admin");
    }
});

it('refuse aussi par paramètre, par en-tête et par numéro déguisé', function () {
    $b = $this->b->id;
    foreach (["reports/financial?company_id={$b}", "reports/sellers-ranking?company={$b}", "reports/expenses?company={$b}", "reports/financial/{$b}abc", "reports/financial?company_id[]={$b}"] as $url) {
        expect(($this->status)($this->userA, $url))->toBe(403, $url);
    }
    // Un numéro à soi dans l'adresse ne couvre pas celui d'un autre en paramètre
    expect(($this->status)($this->userA, "reports/financial/{$this->a->id}?company_id={$b}"))->toBe(403)
        ->and(($this->status)($this->userA, "reports/financial/{$this->a->id}"))->toBe(200)
        ->and(($this->status)($this->userA, 'reports/financial'))->toBe(400);
});

it('refuse les documents d’une autre entreprise', function () {
    $id = ['company_id' => $this->b->id];
    $second = Warehouse::create($id + ['code' => 'B2', 'name' => 'Dépôt', 'type' => 'store', 'is_active' => true]);
    $purchase = Purchase::create($id + ['supplier_id' => $this->product->supplier_id, 'warehouse_id' => $this->warehouse->id, 'status' => 'pending', 'payment_method' => 'cash', 'total' => 3200]);
    $quote = Quote::create($id + ['customer_id' => $this->customer->id, 'user_id' => $this->userB->id, 'quote_date' => now(), 'valid_until' => now()->addMonth(), 'status' => 'draft', 'total' => 4000]);
    $note = DeliveryNote::create($id + ['sale_id' => $this->sale->id, 'customer_id' => $this->customer->id, 'user_id' => $this->userB->id, 'delivery_date' => now(), 'status' => 'pending']);
    $transfer = StockTransfer::create($id + ['reference' => 'TR-1', 'source_warehouse_id' => $this->warehouse->id, 'destination_warehouse_id' => $second->id, 'status' => 'draft', 'transfer_date' => now(), 'requested_by' => $this->userB->id]);
    $inventory = Inventory::create($id + ['warehouse_id' => $this->warehouse->id, 'reference' => 'INV-1', 'name' => 'Inventaire', 'type' => 'full', 'status' => 'draft', 'inventory_date' => now(), 'created_by' => $this->userB->id]);
    $payment = Payment::withoutGlobalScopes()->where('payable_id', $this->sale->id)->first();

    // Ancien employé de B : ses accès restent en base, mais il n'est plus dans l'entreprise
    $former = ($this->adminOf)($this->b);
    $former->warehouses()->attach($this->warehouse->id);
    $this->b->users()->detach($former->id);

    $urls = [
        route('sales.receipt', $this->sale->id), route('sales.invoice', $this->sale->id), route('sales.invoice.preview', $this->sale->id),
        route('payments.receipt', $payment->id), route('purchases.invoice', $purchase->id), route('purchases.invoice.preview', $purchase->id),
        route('quotes.pdf', $quote->id), route('quotes.pdf.preview', $quote->id), route('delivery-notes.pdf', $note->id), route('delivery-notes.pdf.preview', $note->id),
        route('stock-transfers.print', $transfer->id), route('inventories.print', $inventory->id),
        route('pos.report.pdf', $this->session->id) . "?company_id={$this->b->id}", route('pos.report.excel', $this->session->id) . "?company_id={$this->b->id}",
    ];
    foreach ($urls as $url) {
        \Filament\Facades\Filament::setTenant(null);
        expect(($this->status)($this->userA, $url))->toBe(403, "{$url} ouvert à A");
        \Filament\Facades\Filament::setTenant(null);
        expect(($this->status)($former, $url))->toBe(403, "{$url} ouvert à un ancien employé");
        \Filament\Facades\Filament::setTenant(null);
        expect(($this->status)($this->userB, $url))->toBe(200, "{$url} fermé à B");
    }

    // Étiquettes : les produits des autres sont ignorés
    \Filament\Facades\Filament::setTenant(null);
    $labels = route('products.labels.print', ['ids' => $this->product->id]);
    expect(($this->status)($this->userA, $labels))->toBe(404)->and(($this->status)($this->userB, $labels))->toBe(200);
});

it('n’affiche pas le reçu d’un paiement fournisseur comme celui d’une vente', function () {
    $payment = Payment::create(['company_id' => $this->a->id, 'payable_type' => Purchase::class, 'payable_id' => $this->sale->id, 'amount' => 500, 'account_number' => '530000', 'payment_method' => 'cash', 'payment_date' => now()]);

    expect(($this->status)($this->userB, route('payments.receipt', $payment->id)))->toBe(404);
});

it('ferme la caisse d’une autre entreprise', function () {
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/pos/')) {
            expect($route->gatherMiddleware())->toContain(EnsureCompanyAccess::class);
        }
    }
    $header = fn (Company $c) => ['X-Company-Id' => (string) $c->id];

    $this->actingAs($this->userA);
    $this->getJson('/api/pos/products', $header($this->b))->assertForbidden();
    $this->getJson('/api/pos/report/history', $header($this->b))->assertForbidden();
    $this->postJson('/api/pos/session/open', ['opening_amount' => 0], $header($this->b))->assertForbidden();
    expect(CashSession::withoutGlobalScopes()->where('user_id', $this->userA->id)->count())->toBe(0);

    $this->getJson('/api/pos/products', $header($this->a))->assertOk();
    $this->postJson('/api/pos/session/open', ['opening_amount' => 0], $header($this->a))->assertOk();
    $this->actingAs($this->userB)->getJson('/api/pos/products', $header($this->b))->assertOk()->assertSee('Riz');
});

it('ne paie pas avec l’épargne du client d’une autre entreprise', function () {
    $stranger = Customer::create(['company_id' => $this->a->id, 'name' => 'Awa', 'email' => 'awa@example.test']);
    $stranger->deposit(9000);
    $sell = fn (int $customerId) => app(PosService::class)->recordSale(
        companyId: $this->b->id, session: $this->session, items: [['product_id' => $this->product->id, 'quantity' => 1]],
        customerId: $customerId, warehouse: $this->warehouse, savingsAmount: 4000,
    );

    expect($sell($stranger->id)['success'])->toBeFalse()->and((int) $stranger->fresh()->savings_balance)->toBe(9000);

    $this->customer->deposit(9000);
    expect($sell($this->customer->id)['success'])->toBeTrue()->and((int) $this->customer->fresh()->savings_balance)->toBe(5000);
});
