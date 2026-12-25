<?php

use App\Filament\Caisse\Pages\PointOfSale;
use App\Filament\Resources\SaleResource\Pages\ListSales;
use App\Models\AccountingSetting;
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
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * La caisse, par les mêmes adresses que l'écran du caissier.
 *
 * Produit de référence : 4 000 F sans TVA. Fond de caisse : 20 000 F.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $this->warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->first()
        ?? Warehouse::create(['company_id' => $this->company->id, 'code' => 'BTQ', 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);

    $this->cashier = function (array $permissions): User {
        $role = Role::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Caisse', 'slug' => 'caisse-' . Str::random(6)]);
        foreach ($permissions as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => Str::before($slug, '.'), 'action' => 'view'])->id);
        }
        $user = User::factory()->create();
        $this->company->users()->attach($user->id);
        $user->roles()->attach($role->id, ['company_id' => $this->company->id]);
        $user->warehouses()->attach($this->warehouse->id);

        return $user;
    };

    $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste', 'email' => 'grossiste@example.test']);
    $this->product = Product::create([
        'company_id' => $this->company->id, 'name' => 'Riz', 'supplier_id' => $supplier->id,
        'purchase_price' => 3200, 'purchase_price_ht' => 3200, 'price' => 4000, 'sale_price_ht' => 4000,
        'stock' => 0, 'min_stock' => 1, 'unit' => 'sac', 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'prices_include_vat' => false,
    ]);
    $this->warehouse->adjustStock($this->product->id, 100, 'initial', 'Stock de départ');
    $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam', 'email' => 'mariam@example.test', 'phone' => '+229 01 22 22 22 22']);

    $this->actingAs(($this->cashier)(['pos.access', 'pos.sell', 'pos.collect', 'pos.session', 'customers.create']));

    $this->call_ = fn (string $method, string $url, array $data = []) => $this->json($method, '/api/pos' . $url, $data, ['X-Company-Id' => $this->company->id]);
    $this->sell = fn (array $data = []) => ($this->call_)('POST', '/sale', $data + ['items' => [['product_id' => $this->product->id, 'quantity' => 1]], 'payment_method' => 'cash']);
    $this->close = fn (float $counted): array => ($this->call_)('POST', '/session/close', ['closing_amount' => $counted])->assertOk()->json('blind_count_result');
    $this->stock = fn (): float => (float) DB::table('product_warehouse')->where('product_id', $this->product->id)->sum('quantity');
    $this->sales = fn (): int => Sale::withoutGlobalScopes()->count();

    ($this->call_)('POST', '/session/open', ['opening_amount' => 20000])->assertOk();
});

// ── 1. Paiement mixte ───────────────────────────

it('compte dans le tiroir la seule part en espèces d’un paiement mixte', function (array $details, float $cash, float $card, float $mobile) {
    ($this->sell)(['payment_method' => 'mixed', 'payment_details' => $details])->assertOk();

    expect(Sale::withoutGlobalScopes()->first()->payment_details)->toEqual(['cash' => $cash, 'card' => $card, 'mobile' => $mobile]);

    $result = ($this->close)(20000 + $cash);
    expect($result['cash_sales'])->toEqual($cash)->and($result['card_sales'])->toEqual($card)
        ->and($result['mobile_sales'])->toEqual($mobile)->and($result['other_sales'])->toEqual(0)
        ->and($result['difference'])->toEqual(0);
})->with([
    'espèces et mobile' => [['cash' => 1500, 'mobile' => 2500], 1500, 0, 2500],
    'les trois' => [['cash' => 1000, 'card' => 1000, 'mobile' => 2000], 1000, 1000, 2000],
    'carte et mobile' => [['cash' => 0, 'card' => 1000, 'mobile' => 3000], 0, 1000, 3000],
    'monnaie rendue' => [['cash' => 5000, 'mobile' => 2500], 1500, 0, 2500],
]);

it('refuse un paiement mixte sans répartition juste', function (?array $details) {
    ($this->sell)(['payment_method' => 'mixed', 'payment_details' => $details])
        ->assertStatus(422)->assertJsonPath('success', false)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Paiement mixte'));

    expect(($this->sales)())->toBe(0)->and(($this->stock)())->toBe(100.0);
})->with([
    'rien' => [null],
    'tout à zéro' => [['cash' => 0, 'card' => 0, 'mobile' => 0]],
    'trop peu' => [['cash' => 500, 'mobile' => 2500]],
    'trop de mobile' => [['cash' => 0, 'mobile' => 9000]],
    'négatif' => [['cash' => 6000, 'mobile' => -2000]],
]);

it('garde la répartition d’un acompte mixte quand le reste est réglé en espèces', function () {
    ($this->sell)(['payment_method' => 'mixed', 'payment_details' => ['cash' => 1000, 'mobile' => 1500], 'amount_paid' => 2500, 'customer_id' => $this->customer->id])->assertOk();
    $sale = Sale::withoutGlobalScopes()->first();
    ($this->call_)('POST', "/invoices/{$sale->id}/pay", ['amount' => 1500, 'payment_method' => 'cash'])->assertOk()->assertJsonPath('payment_status', 'paid');

    $result = ($this->close)(22500);
    expect($result['cash_sales'])->toEqual(2500)->and($result['mobile_sales'])->toEqual(1500)
        ->and($result['other_sales'])->toEqual(0)->and($result['unpaid_sales'])->toEqual(0)->and($result['difference'])->toEqual(0);
});

it('refuse « mixte » pour encaisser une facture', function () {
    ($this->sell)(['amount_paid' => 0, 'customer_id' => $this->customer->id])->assertOk();
    $sale = Sale::withoutGlobalScopes()->first();

    ($this->call_)('POST', "/invoices/{$sale->id}/pay", ['amount' => 4000, 'payment_method' => 'mixed'])->assertStatus(400);
    expect(Payment::withoutGlobalScopes()->count())->toBe(0);
});

// ── 2. Dette sans nom ───────────────────────────

it('refuse une dette sans client', function (array $data) {
    ($this->sell)($data)->assertStatus(422)->assertJsonPath('message', fn (string $message) => str_contains($message, 'Choisissez le client'));
    expect(($this->sales)())->toBe(0)->and(($this->stock)())->toBe(100.0);
})->with([
    'à crédit' => [['amount_paid' => 0]],
    'partielle' => [['amount_paid' => 1000]],
    'montant négatif' => [['amount_paid' => -500]],
]);

it('refuse une dette au nom du client comptoir', function () {
    ($this->sell)()->assertOk();
    $walkIn = Customer::withoutGlobalScopes()->where('email', 'walkin@pos.local')->first();

    ($this->sell)(['amount_paid' => 0, 'customer_id' => $walkIn->id])->assertStatus(422);
    expect(($this->sales)())->toBe(1);
});

it('accepte la dette d’un client nommé et la vente comptant sans nom', function () {
    ($this->sell)(['amount_paid' => 1000, 'customer_id' => $this->customer->id])->assertOk()->assertJsonPath('payment_status', 'partial')->assertJsonPath('remaining', 3000);
    ($this->sell)()->assertOk()->assertJsonPath('payment_status', 'paid');
    // Tout l'argent est donné : ce n'est pas une dette
    ($this->sell)(['amount_paid' => 4000])->assertOk()->assertJsonPath('payment_status', 'paid');
});

it('ajoute un client depuis la caisse, une seule fois par téléphone', function () {
    $id = ($this->call_)('POST', '/customers', ['name' => ' Koffi ', 'phone' => '0197000000'])->assertOk()->json('customer.id');
    expect(Customer::withoutGlobalScopes()->find($id)->only(['company_id', 'name']))->toBe(['company_id' => $this->company->id, 'name' => 'Koffi']);
    ($this->sell)(['amount_paid' => 0, 'customer_id' => $id])->assertOk();

    ($this->call_)('POST', '/customers', ['name' => 'Autre', 'phone' => '0197000000'])->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'Koffi'));
    ($this->call_)('POST', '/customers', ['name' => 'Client comptoir'])->assertStatus(422);
    ($this->call_)('POST', '/customers', ['name' => '  '])->assertStatus(422);

    $this->actingAs(($this->cashier)(['pos.access', 'pos.sell']));
    ($this->call_)('POST', '/customers', ['name' => 'Interdit'])->assertForbidden();
    expect(Customer::withoutGlobalScopes()->where('name', 'Interdit')->exists())->toBeFalse();
});

it('retrouve à la caisse un client sans e-mail, par son nom ou son téléphone', function (string $query) {
    $id = ($this->call_)('POST', '/customers', ['name' => 'Koffi Mensah', 'phone' => '0197000000'])->assertOk()->json('customer.id');
    $other = Company::create(['name' => 'Autre boutique', 'slug' => 'autre-boutique', 'currency' => 'XOF', 'is_active' => true]);
    Customer::withoutGlobalScopes()->create(['company_id' => $other->id, 'name' => 'Koffi Ailleurs', 'phone' => '0197000009']);

    ($this->call_)('GET', '/customers/search?q=' . urlencode($query))->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $id);
})->with(['nom' => ['koffi'], 'téléphone' => ['01970000']]);

it('garde les clients avec e-mail et cache le client de passage dans la recherche', function () {
    foreach (Customer::WALK_IN_EMAILS as $email) {
        Customer::create(['company_id' => $this->company->id, 'name' => 'Ma passante', 'email' => $email]);
    }

    ($this->call_)('GET', '/customers/search?q=Ma')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $this->customer->id);
});

// ── 3. Coupure de connexion ─────────────────────

it('n’enregistre qu’une fois une vente renvoyée après une coupure', function () {
    $reference = str_repeat('a1', 16);
    $first = ($this->sell)(['reference' => $reference])->assertOk()->json();
    $again = ($this->sell)(['reference' => $reference])->assertOk()->json();

    expect($again['sale_id'])->toBe($first['sale_id'])->and($again['invoice_number'])->toBe($first['invoice_number'])
        ->and(($this->sales)())->toBe(1)->and(Payment::withoutGlobalScopes()->count())->toBe(1)->and(($this->stock)())->toBe(99.0);

    // Une autre vente identique, elle, compte bien
    ($this->sell)(['reference' => str_repeat('b2', 16)])->assertOk();
    expect(($this->sales)())->toBe(2);

    // Même après la fermeture de la caisse, le renvoi retrouve la vente
    expect(($this->close)(28000)['difference'])->toEqual(0);
    ($this->sell)(['reference' => $reference])->assertOk()->assertJsonPath('sale_id', $first['sale_id']);
});

it('n’encaisse qu’une fois un acompte renvoyé après une coupure', function () {
    ($this->sell)(['amount_paid' => 0, 'customer_id' => $this->customer->id])->assertOk();
    $sale = Sale::withoutGlobalScopes()->first();
    $pay = fn () => ($this->call_)('POST', "/invoices/{$sale->id}/pay", ['amount' => 1000, 'payment_method' => 'cash', 'reference' => str_repeat('c3', 16)])->assertOk();

    $pay()->assertJsonPath('collected', 1000)->assertJsonPath('remaining', 3000);
    $pay()->assertJsonPath('collected', 1000)->assertJsonPath('remaining', 3000);
    expect((float) $sale->fresh()->amount_paid)->toBe(1000.0);
});

it('dit si une opération est passée, sans la montrer à une autre entreprise', function () {
    $reference = str_repeat('d4', 16);
    ($this->call_)('GET', "/operations/{$reference}")->assertOk()->assertJsonPath('recorded', null);
    $id = ($this->sell)(['reference' => $reference])->json('sale_id');
    ($this->call_)('GET', "/operations/{$reference}")->assertOk()->assertJsonPath('recorded.sale_id', $id)
        // Clôture aveugle : la réponse ne révèle pas les montants encaissés
        ->assertJsonPath('recorded.session.cash_sales', null);

    $other = Company::create(['name' => 'Autre', 'slug' => 'autre', 'currency' => 'XOF', 'is_active' => true]);
    expect(app(PosService::class)->findRecorded($other->id, $reference))->toBeNull();
    $this->getJson("/api/pos/operations/{$reference}", ['X-Company-Id' => $other->id])->assertForbidden();
});

it('sait toujours faire l’avoir d’une vente de la caisse', function () {
    ($this->sell)(['reference' => str_repeat('e5', 16)])->assertOk();
    $sale = Sale::withoutGlobalScopes()->first();

    $admin = User::factory()->create();
    $admin->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->attach($admin->id);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    Livewire::test(ListSales::class)->callTableAction('credit_note', $sale)->assertHasNoTableActionErrors();
    expect(Sale::withoutGlobalScopes()->where('type', 'credit_note')->first()->pos_reference)->toBeNull();
});

// ── 4. Fermeture ────────────────────────────────

it('détaille la fermeture : tout le total des ventes est expliqué', function () {
    $this->customer->deposit(2000, ['payment_method' => 'cash']);
    ($this->sell)()->assertOk();
    ($this->sell)(['payment_method' => 'mobile'])->assertOk();
    ($this->sell)(['payment_method' => 'card'])->assertOk();
    ($this->sell)(['amount_paid' => 1000, 'customer_id' => $this->customer->id])->assertOk();
    ($this->sell)(['savings_amount' => 2000, 'customer_id' => $this->customer->id])->assertOk();

    $result = ($this->close)(27000);
    expect($result['cash_sales'])->toEqual(7000)->and($result['mobile_sales'])->toEqual(4000)->and($result['card_sales'])->toEqual(4000)
        ->and($result['other_sales'])->toEqual(2000)->and($result['unpaid_sales'])->toEqual(3000)->and($result['total_sales'])->toEqual(20000)
        ->and($result['difference'])->toEqual(0);
});

// ── 5. Prix affiché = prix enregistré ───────────

it('enregistre exactement le total affiché', function (array $product, array $company, int $quantity, float $total) {
    Http::fake(['*' => Http::response(['uid' => 'factice', 'nim' => 'XX00000000', 'codeMECeFDGI' => 'TEST'])]);
    $this->company->update($company);
    AccountingSetting::where('company_id', $this->company->id)->delete();
    AccountingSetting::create(['company_id' => $this->company->id, 'is_vat_franchise' => $company['franchise'] ?? false]);
    $this->product->update($product);

    // Les trois chemins par lesquels la caisse trouve un prix
    $listed = ($this->call_)('GET', '/products')->assertOk()->json('0');
    expect(($this->call_)('GET', '/products/search?q=Riz')->json('0'))->toEqual($listed);
    expect(app(PosService::class)->getProductByBarcode($this->company->id, $this->product->code, $this->warehouse))->toEqual($listed);

    $shown = round(round(($listed['selling_price'] + $listed['tax_specific']) * $quantity, 2));
    expect($shown)->toBe($total);

    $line = ['items' => [['product_id' => $this->product->id, 'quantity' => $quantity]]];
    ($this->sell)($line + ['total' => $shown])->assertOk()->assertJsonPath('total', fn ($recorded) => (float) $recorded === $total);

    $sale = Sale::withoutGlobalScopes()->with('items')->first();
    expect((float) $sale->items->sum('total_price'))->toBe($total)
        ->and((float) $sale->total_ht + (float) $sale->total_vat + (float) $sale->items->sum('tax_specific_total'))->toBe($total);

    expect(($this->close)(20000 + $total)['difference'])->toEqual(0);
})->with([
    'hors taxe' => [['price' => 10000, 'vat_rate_sale' => 18], [], 1, 11800.0],
    'hors taxe, centimes' => [['price' => 333, 'vat_rate_sale' => 18], [], 10, 3929.0],
    'hors taxe et taxe spécifique' => [['price' => 1000, 'vat_rate_sale' => 18, 'tax_specific_amount' => 50], [], 3, 3690.0],
    'TTC' => [['price' => 10000, 'vat_rate_sale' => 18, 'prices_include_vat' => true], [], 1, 10000.0],
    'TTC, petits prix' => [['price' => 50, 'vat_rate_sale' => 18, 'prices_include_vat' => true], [], 20, 1000.0],
    'TTC avec e-MCeF : prix recalculé depuis le HT transmis' => [['price' => 10000, 'vat_rate_sale' => 18, 'prices_include_vat' => true], ['emcef_enabled' => true, 'emcef_token' => 'factice', 'emcef_nim' => 'XX00000000'], 1, 10001.0],
    'franchise, prix hors taxe' => [['price' => 10000, 'vat_rate_sale' => 18], ['franchise' => true], 1, 10000.0],
    'franchise, prix TTC' => [['price' => 10000, 'vat_rate_sale' => 18, 'prices_include_vat' => true], ['franchise' => true], 1, 10000.0],
    'sans TVA' => [['price' => 4000], [], 2, 8000.0],
]);

it('refuse la vente si le prix a changé depuis l’affichage', function () {
    $this->product->update(['price' => 4500]);

    ($this->sell)(['total' => 4000])->assertStatus(422)->assertJsonPath('price_changed', true);
    expect(($this->sales)())->toBe(0)->and(($this->stock)())->toBe(100.0);
    ($this->sell)(['total' => 4500])->assertOk();
});

it('annule exactement le montant TTC dans l’avoir', function () {
    $this->product->update(['price' => 50, 'vat_rate_sale' => 18, 'prices_include_vat' => true]);
    ($this->sell)(['items' => [['product_id' => $this->product->id, 'quantity' => 20]], 'total' => 1000])->assertOk();
    $sale = Sale::withoutGlobalScopes()->first();

    $admin = User::factory()->create();
    $admin->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->attach($admin->id);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);
    Livewire::test(ListSales::class)->callTableAction('credit_note', $sale)->assertHasNoTableActionErrors();

    $note = Sale::withoutGlobalScopes()->where('type', 'credit_note')->with('items')->first();
    expect(abs((float) $note->total))->toBe(1000.0)->and((float) $note->items->sum('total_price'))->toBe(1000.0);
});

it('affiche et enregistre le même prix sur l’ancien écran de caisse', function (array $product, float $total) {
    $this->product->update($product);
    Filament::setTenant($this->company);
    $page = new PointOfSale();

    expect((float) round($page->searchProducts('Riz')[0]['selling_price']))->toBe($total)
        ->and((float) round($page->getProductByBarcode($this->product->code)['selling_price']))->toBe($total);
    expect($page->recordSale(['items' => [['product_id' => $this->product->id, 'quantity' => 1]]])['success'])->toBeTrue();
    expect((float) Sale::withoutGlobalScopes()->first()->total)->toBe($total);
})->with([
    'sans TVA' => [['price' => 4000], 4000.0],
    'hors taxe' => [['price' => 10000, 'vat_rate_sale' => 18], 11800.0],
    'TTC' => [['price' => 10000, 'vat_rate_sale' => 18, 'prices_include_vat' => true], 10000.0],
]);
