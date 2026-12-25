<?php

use App\Filament\Pages\CustomersRanking;
use App\Filament\Pages\EmcefReport;
use App\Filament\Pages\SellersRanking;
use App\Filament\Pages\WarehouseComparison;
use App\Filament\Resources\CustomerResource\Pages\ViewCustomer;
use App\Filament\Resources\CustomerResource\RelationManagers\PurchasedProductsRelationManager;
use App\Filament\Resources\SaleResource\Pages\ListSales;
use App\Filament\Widgets\SalesChart;
use App\Filament\Widgets\StatsOverview;
use App\Filament\Widgets\TopCustomersWidget;
use App\Filament\Widgets\TopProductsWidget;
use App\Filament\Widgets\TopSellersWidget;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosService;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Un avoir annule une vente : son montant sort de tous les totaux de ventes,
 * le jour où l'avoir est fait, et la vente annulée n'est plus comptée.
 *
 * Riz 4 000 F, huile 1 000 F, sans TVA.
 */
beforeEach(function () {
    $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(10, 0));

    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    $this->user = User::factory()->create(['name' => 'Awa']);
    $this->user->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->syncWithoutDetaching([$this->user->id]);
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->first()
        ?? Warehouse::create(['company_id' => $this->company->id, 'code' => 'BTQ', 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);
    $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste', 'phone' => '0197000000']);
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
    $this->kofi = Customer::create(['company_id' => $this->company->id, 'name' => 'Koffi', 'email' => 'koffi@example.test']);
    $this->session = CashSession::openSession($this->company->id, $this->user->id, 20000);

    $this->sell = function (Product $product, int $quantity, Customer $customer): Sale {
        $result = app(PosService::class)->recordSale(
            companyId: $this->company->id, session: $this->session, paymentMethod: 'cash', warehouse: $this->warehouse,
            items: [['product_id' => $product->id, 'quantity' => $quantity]], customerId: $customer->id,
        );
        expect($result['success'])->toBeTrue();

        return Sale::withoutGlobalScopes()->latest('id')->first();
    };
    $this->credit = function (Sale $sale): Sale {
        Livewire::test(ListSales::class)->callTableAction('credit_note', $sale)->assertHasNoTableActionErrors();
        $note = Sale::withoutGlobalScopes()->latest('id')->first();
        expect($note->type)->toBe('credit_note');

        return $note;
    };

    /** Appelle une méthode protégée d'un widget ou d'une page. */
    $this->read = fn (object $target, string $method): mixed => (new ReflectionMethod($target, $method))->invoke($target);
    $this->stats = fn (): array => collect(($this->read)(new StatsOverview(), 'getStats'))
        ->mapWithKeys(fn ($stat) => [$stat->getLabel() => [(string) $stat->getValue(), (string) $stat->getDescription(), $stat->getChart()]])->all();
    $this->chart = fn (): array => array_map('floatval', ($this->read)(new SalesChart(), 'getData')['datasets'][0]['data']);
    $this->range = fn (): array => [$this->company->id, now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()];
});

it('retire la vente annulée du tableau de bord et du graphique', function () {
    ($this->sell)($this->rice, 1, $this->mariam);
    $sale = ($this->sell)($this->rice, 2, $this->mariam);
    expect(($this->stats)()['CA du mois'][0])->toBe('12 000 FCFA')->and(($this->chart)())->toBe([12000.0]);

    ($this->credit)($sale);

    $stats = ($this->stats)();
    expect($stats['CA du mois'][0])->toBe('4 000 FCFA')
        ->and(array_map('floatval', $stats['CA du mois'][2]))->toBe([0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 4000.0])
        ->and($stats['CA aujourd\'hui'][0])->toBe('4 000 FCFA')
        ->and($stats['CA aujourd\'hui'][1])->toBe('1 vente(s) aujourd\'hui')
        ->and($stats['Ventes du mois'][0])->toBe('1')
        ->and($stats['Ventes du mois'][1])->toBe('Panier moyen : 4 000 FCFA')
        ->and(($this->chart)())->toBe([4000.0]);
});

it('déduit aussi un avoir ancien enregistré en négatif', function () {
    ($this->sell)($this->rice, 1, $this->mariam);
    $note = ($this->credit)(($this->sell)($this->rice, 2, $this->mariam));
    Sale::withoutGlobalScopes()->whereKey($note->id)->update(['total' => -8000, 'total_ht' => -8000, 'emcef_status' => 'certified']);

    expect(($this->stats)()['CA du mois'][0])->toBe('4 000 FCFA')->and(($this->chart)())->toBe([4000.0]);

    $report = new EmcefReport();
    $report->selectedMonth = now()->month;
    $report->selectedYear = now()->year;
    $stats = $report->getMonthlyStats();
    expect((float) $stats['credit_notes_ttc'])->toBe(8000.0)->and((float) $stats['net_ttc'])->toBe(-8000.0);
});

it("déduit l'avoir le jour où il est fait, sans changer les mois passés", function () {
    $today = now();
    $this->travelTo($today->copy()->subMonthNoOverflow());
    $old = ($this->sell)($this->rice, 1, $this->mariam);
    $this->travelTo($today);
    ($this->sell)($this->rice, 3, $this->kofi);
    ($this->credit)($old);

    $stats = ($this->stats)();
    // 12 000 vendus - 4 000 rendus ; la vente moyenne reste celle de la vente faite
    expect($stats['CA du mois'][0])->toBe('8 000 FCFA')
        ->and($stats['CA du mois'][1])->toBe('+100% vs mois dernier')
        ->and($stats['Ventes du mois'])->toMatchArray(['1', 'Panier moyen : 12 000 FCFA']);
});

it('retire la vente annulée des classements', function () {
    ($this->sell)($this->oil, 3, $this->mariam);
    ($this->credit)(($this->sell)($this->rice, 5, $this->mariam));
    ($this->credit)(($this->sell)($this->rice, 2, $this->kofi));

    $sellers = SellersRanking::buildData(...($this->range)());
    expect($sellers['total_ca'])->toBe(3000.0)
        ->and($sellers['total_sales'])->toBe(1)
        ->and($sellers['sellers'][0])->toMatchArray(['name' => 'Awa', 'nb' => 1, 'ca' => 3000.0, 'max_sale' => 3000.0, 'avg' => 3000.0])
        ->and($sellers['biggest']['amount'])->toBe(3000.0);

    $customers = CustomersRanking::buildData(...($this->range)());
    expect($customers['clients_count'])->toBe(1)
        ->and($customers['customers'][0])->toMatchArray(['name' => 'Mariam', 'nb' => 1, 'ca' => 3000.0, 'max_sale' => 3000.0])
        ->and($customers['biggest']['amount'])->toBe(3000.0);

    expect(($this->read)(new TopSellersWidget(), 'getViewData'))->sellers->toHaveCount(1)
        ->sellers->{0}->ca->toBe(3000.0)
        ->biggest->amount->toBe(3000.0);
    expect(($this->read)(new TopCustomersWidget(), 'getViewData')['customers'])->toHaveCount(1)
        ->{0}->toMatchArray(['name' => 'Mariam', 'nb' => 1, 'ca' => 3000.0]);

    Livewire::test(SellersRanking::class)->assertOk();
    Livewire::test(CustomersRanking::class)->assertOk()->assertSee('Mariam')->assertDontSee('Koffi')
        ->mountAction('viewArticles', ['customer' => $this->mariam->id])->assertSee('Huile')->assertDontSee('Riz');
});

it('retire les articles rendus des produits vendus et de la fiche client', function () {
    ($this->sell)($this->rice, 1, $this->mariam);
    ($this->credit)(($this->sell)($this->rice, 2, $this->mariam));
    ($this->credit)(($this->sell)($this->oil, 9, $this->mariam));

    expect((new TopProductsWidget())->getTopProducts())->toBe([['name' => 'Riz', 'qty' => 1.0, 'revenue' => 4000.0]]);

    Livewire::test(PurchasedProductsRelationManager::class, ['ownerRecord' => $this->mariam, 'pageClass' => ViewCustomer::class])
        ->assertOk()->assertSee('Riz')->assertSee('4 000 XOF')->assertDontSee('Huile')->assertCountTableRecords(1);
});

it('déduit les avoirs de la comparaison des boutiques', function () {
    ($this->sell)($this->rice, 1, $this->mariam);
    ($this->credit)(($this->sell)($this->rice, 2, $this->mariam));

    $page = new WarehouseComparison();
    $page->selectedMonth = now()->month;
    $page->selectedYear = now()->year;

    $shop = collect($page->getWarehouseStats()['warehouses'])->firstWhere('id', $this->warehouse->id);
    expect($shop)->toMatchArray(['current_count' => 1, 'current_ca' => 4000.0, 'current_ht' => 4000.0, 'avg_basket' => 4000]);

    $line = collect($page->getMonthlyEvolution()['datasets'])->firstWhere('name', $this->warehouse->name);
    expect((float) last($line['data']))->toBe(4000.0);
});

it('retire la vente annulée des marchandises à retirer', function () {
    $kept = ($this->sell)($this->rice, 1, $this->kofi);
    $sale = ($this->sell)($this->rice, 2, $this->mariam);
    Sale::withoutGlobalScopes()->whereKey([$kept->id, $sale->id])->update(['delivery_status' => 'to_deliver', 'delivered_at' => null]);
    expect(($this->stats)()['Ventes à retirer'][0])->toBe('2');

    $kept->refresh();
    $sale->refresh();
    $note = ($this->credit)($sale);

    expect(($this->stats)()['Ventes à retirer'][0])->toBe('1')
        ->and($kept->fresh()->delivery_status_label)->toBe('À retirer')
        ->and($sale->fresh()->delivery_status_label)->toBe('Annulé')
        ->and($note->isAwaitingCollection())->toBeFalse();

    Livewire::test(ListSales::class)
        ->loadTable()
        ->filterTable('delivery_status', 'to_deliver')
        ->assertCanSeeTableRecords([$kept])->assertCanNotSeeTableRecords([$sale, $note])
        ->assertTableActionVisible('mark_delivered', $kept)
        ->filterTable('delivery_status', null)
        ->assertCanSeeTableRecords([$kept, $sale, $note])
        ->assertTableActionHidden('mark_delivered', $sale)
        ->assertTableActionHidden('mark_delivered', $note);

    // Les documents d'une vente annulée ne permettent plus de retirer la marchandise
    $ticket = fn (Sale $s) => $this->get(route('sales.receipt', ['saleId' => $s->id]))->assertOk();
    $ticket($kept)->assertSee('MARCHANDISE À RETIRER');
    $ticket($sale)->assertDontSee('MARCHANDISE À RETIRER');

    // Une seule facture PDF par processus : son modèle déclare une fonction PHP
    $pdf = view('sales.invoice-pdf', ['sale' => $note->fresh(), 'company' => $this->company, 'verificationUrl' => '', 'verificationCode' => ''])->render();
    expect($pdf)->toContain($note->invoice_number)->not->toContain('<strong>Marchandise à retirer</strong>');
});
