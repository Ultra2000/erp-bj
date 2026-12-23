<?php

use App\Models\CashSession;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SavingsTransaction;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Filament\Resources\SaleResource\Pages\ListSales;
use App\Services\PosService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/* epargne:a-rembourser : ventes annulées avant la correction, sans rien modifier. */
beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Awa']);
    $this->user->forceFill(['is_super_admin' => true])->save();
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    // Boutique avec un article à 4 000 F et un client ayant 10 000 F d'épargne
    $this->shop = function (string $name, string $client): object {
        $slug = str($name)->slug()->toString();
        $company = Company::create(['name' => $name, 'slug' => $slug, 'currency' => 'XOF', 'is_active' => true]);
        $company->users()->syncWithoutDetaching([$this->user->id]);
        Filament::setTenant($company);
        $warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->first()
            ?? Warehouse::create(['company_id' => $company->id, 'code' => 'W' . $company->id, 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Grossiste', 'email' => "g-{$slug}@example.test"]);
        $product = Product::create([
            'company_id' => $company->id, 'name' => 'Riz', 'supplier_id' => $supplier->id,
            'purchase_price' => 3200, 'purchase_price_ht' => 3200, 'price' => 4000, 'sale_price_ht' => 4000,
            'stock' => 100, 'min_stock' => 1, 'unit' => 'sac', 'vat_rate_sale' => 0, 'vat_rate_purchase' => 0, 'prices_include_vat' => false,
        ]);
        $warehouse->adjustStock($product->id, 100, 'initial', 'Stock de départ');
        $customer = Customer::create(['company_id' => $company->id, 'name' => $client, 'email' => "c-{$slug}@example.test", 'phone' => '97000000']);
        $customer->deposit(10000, ['payment_method' => 'cash']);

        return (object) ['company' => $company, 'warehouse' => $warehouse, 'product' => $product, 'customer' => $customer,
            'session' => CashSession::openSession($company->id, $this->user->id, 20000)];
    };

    $this->sell = function (object $shop, int $savings): Sale {
        $result = app(PosService::class)->recordSale(
            companyId: $shop->company->id, session: $shop->session, items: [['product_id' => $shop->product->id, 'quantity' => 1]],
            paymentMethod: 'cash', customerId: $shop->customer->id, warehouse: $shop->warehouse, savingsAmount: $savings,
        );
        expect($result['success'])->toBeTrue();

        return Sale::withoutGlobalScopes()->latest('id')->first();
    };

    // Remet la base dans l'état laissé par l'ancienne version : épargne jamais rendue
    $this->forgetRefund = function (object $shop, Sale $sale): void {
        $refund = SavingsTransaction::withoutGlobalScopes()->where('sale_id', $sale->id)->where('type', 'refund')->sole();
        DB::table('customers')->where('id', $shop->customer->id)->decrement('savings_balance', $refund->amount);
        $refund->delete();
    };
    $this->credit = function (object $shop, Sale $sale): Sale {
        Livewire::test(ListSales::class)->callTableAction('credit_note', $sale)->assertHasNoTableActionErrors();

        return $sale->creditNotes()->first();
    };
    $this->run = function (array $options = []): string {
        // La commande tourne sur le serveur : ni utilisateur, ni entreprise courante
        Filament::setTenant(null);
        auth()->logout();
        expect(Artisan::call('epargne:a-rembourser', $options))->toBe(0);

        return preg_replace('/\s+/u', ' ', Artisan::output());
    };
});

it("liste l'avoir et l'annulation non remboursés, sans rien modifier", function () {
    $shop = ($this->shop)('Boutique A', 'Mariam');
    $credited = ($this->sell)($shop, 3000);
    $note = ($this->credit)($shop, $credited);
    ($this->forgetRefund)($shop, $credited);
    $cancelled = ($this->sell)($shop, 1500);
    app(PosService::class)->cancelSale($shop->company->id, $cancelled->id);
    ($this->forgetRefund)($shop, $cancelled);

    $snapshot = fn () => collect(['customers', 'savings_transactions', 'sales', 'payments', 'cash_sessions', 'products'])
        ->map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson())->all();
    $before = $snapshot();
    $output = ($this->run)();

    expect($output)->toContain('Mariam')->toContain('97000000')
        ->toContain($credited->invoice_number)->toContain($note->invoice_number)->toContain('3 000 F')
        ->toContain($cancelled->invoice_number)->toContain('Annulation caisse')->toContain('1 500 F')
        ->toContain('2 vente(s), 1 client(s), total à rendre : 4 500 F')
        ->toContain('5 500 F') // solde actuel
        ->not->toContain('À vérifier')
        ->and($snapshot())->toBe($before);
});

it('ignore les ventes valables, sans épargne ou déjà remboursées', function () {
    $shop = ($this->shop)('Boutique A', 'Mariam');
    ($this->sell)($shop, 1000);                               // toujours valable
    ($this->credit)($shop, ($this->sell)($shop, 0));          // sans épargne
    ($this->credit)($shop, ($this->sell)($shop, 3000));       // rendue par la nouvelle version

    expect(($this->run)())->toContain('Aucune épargne à rendre');
});

it('signale un crédit du même montant saisi après coup', function () {
    $shop = ($this->shop)('Boutique A', 'Mariam');
    $sale = ($this->sell)($shop, 3000);
    ($this->credit)($shop, $sale);
    ($this->forgetRefund)($shop, $sale);
    $shop->customer->fresh()->deposit(2000, ['payment_method' => 'cash']);
    expect(($this->run)())->not->toContain('À vérifier');

    $shop->customer->fresh()->deposit(3000, ['payment_method' => 'cash']);
    expect(($this->run)())->toContain('À vérifier : dépôt du même montant');
});

it('sépare les entreprises et accepte le filtre --company', function () {
    $shops = [($this->shop)('Boutique A', 'Mariam'), ($this->shop)('Boutique B', 'Koffi')];
    foreach ($shops as $shop) {
        Filament::setTenant($shop->company);
        $sale = ($this->sell)($shop, 2000);
        ($this->credit)($shop, $sale);
        ($this->forgetRefund)($shop, $sale);
    }

    expect(($this->run)())->toContain('Boutique A')->toContain('Boutique B')
        ->and(($this->run)(['--company' => $shops[1]->company->id]))->toContain('Koffi')->not->toContain('Mariam');

    $this->artisan('epargne:a-rembourser', ['--company' => 999999])->assertFailed();
});
