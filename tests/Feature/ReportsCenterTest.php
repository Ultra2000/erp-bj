<?php

use App\Filament\Pages\AccountingReports;
use App\Filament\Pages\EmcefReport;
use App\Filament\Pages\ReportsCenter;
use App\Filament\Pages\SellersRanking;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActivityReportService;
use App\Support\DateHelper;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\PdfText;

/*
 * Centre de rapports : les chiffres sont relus dans le PDF ou le CSV téléchargé.
 *
 * Lampe : saisie TVA comprise, 1 180 à l'achat (1 000 HT), 1 770 à la vente
 * (1 500 HT), TVA 18 %. 10 au départ dans la boutique.
 */
beforeEach(function () {
    $this->travelTo('2026-06-15 10:00:00');

    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true, 'phone' => '0197000000', 'tax_number' => '3201900000000']);
    $this->company->update(['settings' => ['modules' => ['accounting' => true, 'sales' => true, 'pos' => true, 'purchases' => true, 'stock' => true]]]);
    $this->user = User::factory()->create();
    $this->user->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->syncWithoutDetaching([$this->user->id]);
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->shop = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->first()
        ?? Warehouse::create(['company_id' => $this->company->id, 'code' => 'BTQ', 'name' => 'Boutique', 'type' => 'store', 'is_default' => true, 'is_active' => true]);
    $this->shop->update(['name' => 'Boutique Centre']);
    $this->depot = Warehouse::create(['company_id' => $this->company->id, 'code' => 'DEP', 'name' => 'Dépôt Akpakpa', 'type' => 'warehouse', 'is_active' => true]);
    $this->supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Grossiste', 'email' => 'grossiste@example.test']);
    $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Awa', 'phone' => '0197000001', 'address' => 'Cotonou']);

    $this->product = fn (string $name, float $stock, array $more = []) => tap(Product::create($more + [
        'company_id' => $this->company->id, 'name' => $name, 'supplier_id' => $this->supplier->id,
        'purchase_price' => 1180, 'price' => 1770, 'vat_rate_sale' => 18, 'vat_rate_purchase' => 18, 'vat_category' => 'A',
        'prices_include_vat' => true, 'stock' => $stock, 'min_stock' => 1, 'unit' => 'pièce',
    ]), function (Product $product) use ($stock) {
        if ((float) $product->getStockInWarehouse($this->shop->id) === 0.0) {
            $this->shop->adjustStock($product->id, $stock, 'initial', 'Stock de départ');
        }
    });
    $this->lamp = ($this->product)('Lampe', 10);

    $this->sell = function (Product $product, float $quantity = 1, array $more = [], array $line = []): Sale {
        $sale = Sale::create($more + [
            'company_id' => $this->company->id, 'warehouse_id' => $this->shop->id, 'customer_id' => $this->customer->id,
            'payment_method' => 'cash', 'status' => 'completed', 'type' => 'invoice', 'discount_percent' => 0,
        ]);
        $sale->items()->create($line + [
            'product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => 1500, 'unit_price_ht' => 1500,
            'vat_rate' => 18, 'vat_category' => 'A',
        ]);
        $sale->calculateTotal();

        return $sale->fresh();
    };

    $this->pdf = function (string $route, array $query = []): string {
        $response = $this->get(route($route, ['companyId' => $this->company->id] + $query))->assertOk();

        return PdfText::of($response->getContent());
    };
    $this->csv = function (array $query = []): array {
        $lines = explode("\n", trim($this->get(route('reports.inventory-export', ['companyId' => $this->company->id] + $query))->assertOk()->streamedContent()));
        $rows = array_map(fn ($line) => str_getcsv($line, ';'), $lines);
        $rows[0][0] = 'Référence';

        return collect(array_slice($rows, 1))->mapWithKeys(fn ($row) => [$row[2] => array_combine($rows[0], $row)])->all();
    };
});

it('compte le stock réel dans la synthèse, l’état des stocks et le CSV', function () {
    ($this->sell)($this->lamp, 4);
    expect((float) $this->lamp->fresh()->getStockInWarehouse($this->shop->id))->toBe(6.0);

    // 6 lampes : 6 × 1 000 HT et 6 × 1 770 TTC
    expect(($this->pdf)('reports.financial'))->toContain('6 000 FCFA')->toContain('10 620 FCFA')
        ->and(($this->pdf)('reports.stock-status'))->toContain('6 000 FCFA')->toContain('10 620 FCFA');

    $row = ($this->csv)()['Lampe'];
    expect($row['Stock actuel'])->toBe('6')
        ->and($row['Valeur stock (achat HT)'])->toBe('6000,00')
        ->and($row['Valeur stock (vente TTC)'])->toBe('10620,00');
});

it('écrit le prix d’achat hors taxe et le prix de vente TTC, quel que soit le mode de saisie', function () {
    ($this->product)('Savon hors taxe', 5, ['purchase_price' => 1000, 'price' => 1500, 'prices_include_vat' => false]);
    ($this->product)('Prix rond', 5, ['price' => 1000]);
    $csv = ($this->csv)();

    foreach (['Lampe', 'Savon hors taxe'] as $name) {
        expect($csv[$name]['Prix achat HT'])->toBe('1000,00')->and($csv[$name]['Prix vente TTC'])->toBe('1770,00');
    }
    // Le prix saisi est repris tel quel, sans perdre un franc dans l'arrondi
    expect($csv['Prix rond']['Prix vente TTC'])->toBe('1000,00');
});

it('affiche les quantités à virgule sans les arrondir', function () {
    $rice = ($this->product)('Riz au kilo', 5000, ['unit' => 'kg']);
    ($this->sell)($rice, 1.5);

    expect(($this->pdf)('reports.stock-status'))->toContain('4 998,5')->not->toContain('4,999')
        ->and(($this->csv)()['Riz au kilo']['Stock actuel'])->toBe('4998,5')
        ->and(($this->pdf)('reports.sales-journal'))->toContain('1 art. (1,5 u.)')
        ->and(($this->pdf)('reports.profit'))->toContain('Riz au kilo 1,5 2 250');
});

it('nomme le bon entrepôt', function () {
    $this->shop->adjustStock($this->lamp->id, -4, 'transfer_out', 'Vers le dépôt');
    $this->depot->adjustStock($this->lamp->id, 4, 'transfer_in', 'De la boutique');
    ($this->product)('Chaise', 3);

    $depot = ($this->pdf)('reports.stock-status', ['warehouse_id' => $this->depot->id]);
    expect($depot)->toContain('Entrepôt : Dépôt Akpakpa')->toContain('Lampe')->toContain('4 000 FCFA')
        ->not->toContain('Boutique Centre')->not->toContain('Chaise');

    // Sans filtre : la répartition s'il y en a plusieurs, sinon l'entrepôt
    $csv = ($this->csv)();
    expect($csv['Lampe']['Entrepôt'])->toBe('Boutique Centre (6), Dépôt Akpakpa (4)')
        ->and($csv['Lampe']['Stock actuel'])->toBe('10')
        ->and($csv['Chaise']['Entrepôt'])->toBe('Boutique Centre')
        ->and(($this->csv)(['warehouse_id' => $this->depot->id])['Lampe'])->toMatchArray(['Entrepôt' => 'Dépôt Akpakpa', 'Stock actuel' => '4']);
});

it('refuse l’entrepôt d’une autre entreprise', function () {
    $other = Company::create(['name' => 'Autre', 'slug' => 'autre', 'is_active' => true]);
    $foreign = Warehouse::withoutGlobalScopes()->where('company_id', $other->id)->first()
        ?? Warehouse::create(['company_id' => $other->id, 'code' => 'X', 'name' => 'Secret', 'type' => 'store', 'is_active' => true]);

    foreach (['reports.stock-status', 'reports.stock-movements', 'reports.inventory-export'] as $route) {
        $this->get(route($route, ['companyId' => $this->company->id, 'warehouse_id' => $foreign->id]))->assertNotFound();
    }
});

it('range une vente faite après minuit dans le bon jour, le bon mois et la bonne année', function () {
    $this->travelTo('2026-12-31 23:30:00'); // 1er janvier 2027, 00 h 30 au Bénin
    ($this->sell)($this->lamp);
    Purchase::create(['company_id' => $this->company->id, 'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->shop->id, 'status' => 'completed', 'payment_method' => 'cash', 'total' => 1180, 'total_ht' => 1000, 'total_vat' => 180]);

    $year = fn (int $y) => new ActivityReportService($this->company->id, "{$y}-01-01", "{$y}-12-31");
    expect($year(2026)->salesTotals()['count'])->toBe(0)
        ->and($year(2027)->salesTotals()['count'])->toBe(1)
        ->and($year(2027)->purchasesTotals()['count'])->toBe(1)
        ->and(array_keys($year(2027)->byMonth()))->toBe(['2027-01'])
        ->and(SellersRanking::buildData($this->company->id, '2026-12-01', '2026-12-31')['total_sales'])->toBe(0)
        ->and(SellersRanking::buildData($this->company->id, '2027-01-01', '2027-01-31')['total_sales'])->toBe(1);

    // Les pages proposent aussi la nouvelle année, et les rapports l'utilisent sans date
    Livewire::test(ReportsCenter::class)
        ->assertSet('financial_start_date', '2027-01-01')
        ->assertSet('sales_start_date', '2027-01-01')
        ->assertSet('sales_end_date', '2027-01-01')
        ->assertSet('movements_start_date', '2027-01-01');
    Livewire::test(AccountingReports::class)->assertSet('data.start_date', '2027-01-01');
    Livewire::test(SellersRanking::class)->assertSet('start_date', '2027-01-01');
    expect(($this->pdf)('reports.sales-journal'))->toContain('Du 01/01/2027 au 01/01/2027')->toContain('1 770 FCFA');
});

it('range aussi la facture e-MCeF de minuit et demi dans le bon mois', function () {
    $this->company->forceFill(['emcef_enabled' => true])->save();
    $this->travelTo('2026-06-30 23:30:00');
    $sale = ($this->sell)($this->lamp);
    Sale::withoutGlobalScopes()->whereKey($sale->id)->update(['emcef_status' => 'certified', 'emcef_nim' => 'NIM123', 'emcef_certified_at' => now()]);

    $count = function (int $month): int {
        $page = new EmcefReport();
        [$page->selectedYear, $page->selectedMonth] = [2026, $month];

        return $page->getMonthlyStats()['total_invoices'];
    };
    expect($count(6))->toBe(0)->and($count(7))->toBe(1);

    $page = new EmcefReport();
    $page->mount();
    ob_start();
    $page->exportPdf()->sendContent();
    expect(PdfText::of(ob_get_clean()))->toContain('RAPPORT E-MCEF')->toContain('Juillet 2026')->toContain($sale->invoice_number)->toContain('NIM123')->toContain('01/07/2026 00:30');
});

it('remet dans l’ordre des dates inversées et ignore une date illisible', function () {
    expect(array_map(fn ($d) => $d->toDateString(), DateHelper::days('2026-05-31', '2026-05-01')))->toBe(['2026-05-01', '2026-05-31'])
        ->and(array_map(fn ($d) => $d->toDateString(), DateHelper::days('2026-02-31', 'demain')))->toBe(['2026-06-01', '2026-06-15'])
        ->and(($this->pdf)('reports.sales-journal', ['start_date' => 'xx', 'end_date' => '']))->toContain('Du 01/06/2026 au 15/06/2026');
});

it('écrit le numéro de l’achat dans le journal', function () {
    $purchase = Purchase::create(['company_id' => $this->company->id, 'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->shop->id, 'status' => 'completed', 'payment_method' => 'cash', 'total' => 1180, 'total_ht' => 1000, 'total_vat' => 180]);

    expect($purchase->invoice_number)->toStartWith('ACH-')
        ->and(($this->pdf)('reports.purchases-journal'))->toContain($purchase->invoice_number)->toContain('1 180 FCFA');
});

it('montre la taxe spécifique : HT + TVA + taxe = TTC, avoirs déduits', function () {
    expect(($this->pdf)('reports.sales-journal'))->not->toContain('TAXE SP');

    ($this->sell)($this->lamp, 2, [], ['tax_specific_amount' => 25]);
    ($this->sell)($this->lamp, 1, ['type' => 'credit_note'], ['tax_specific_amount' => 25]);

    $totals = (new ActivityReportService($this->company->id, '2026-06-01', '2026-06-30'))->salesTotals();
    expect($totals['total_specific'])->toBe(25.0)
        ->and($totals['total_ht'] + $totals['total_tva'] + $totals['total_specific'])->toBe($totals['total_ttc']);

    expect(($this->pdf)('reports.sales-journal'))->toContain('TAXE SPÉC.')->toContain('3 000 540 50 3 590')->toContain('-1 500 -270 -25 -1 795')
        ->and(($this->pdf)('reports.financial'))->toContain('Taxe spécifique 25 FCFA');
});

it('ne confond plus taux de marge et taux de marque', function () {
    ($this->sell)($this->lamp, 2); // 3 000 HT, coût 2 000 : bénéfice 1 000

    expect(($this->pdf)('reports.profit'))
        ->toContain('Lampe 2 3 000 2 000 1 000 50,0 % 33,3 %')
        ->toContain('BÉNÉFICE BRUT 1 000 FCFA avant les dépenses')
        ->toMatch('/Taux de marge 50,0 % bénéfice \/ coût/iu')
        ->toMatch('/Taux de marque 33,3 % bénéfice \/ prix de vente/iu');

    Livewire::test(ReportsCenter::class)->assertSee('Bénéfice brut')->assertDontSee('bénéfice net')->assertDontSee('Bénéfice réel');
});

it('liste les ventes à perte et les produits sans prix d’achat', function () {
    ($this->sell)($this->lamp, 1, [], ['unit_price' => 500, 'unit_price_ht' => 500]);
    $gift = ($this->product)('Cadeau', 5, ['purchase_price' => 0]);
    ($this->sell)($gift);

    expect(($this->pdf)('reports.profit'))->toContain('PRODUITS VENDUS À PERTE (1)')->toContain('-500 -50,0 % -100,0 %')->toContain('Cadeau *')->toContain('surestimé');
});

it('ne propose l’e-MCeF qu’aux entreprises qui l’utilisent', function () {
    Livewire::test(ReportsCenter::class)->assertOk()->assertDontSee('e-MCeF')->assertSee('Rapport TVA');

    $this->company->forceFill(['emcef_enabled' => true])->save();
    Filament::setTenant($this->company->fresh());
    Livewire::test(ReportsCenter::class)->assertSee('Accéder au rapport e-MCeF');
});

it('imprime les mouvements de stock', function () {
    $this->travelTo('2026-06-16 23:30:00'); // le 17 à 00 h 30
    ($this->sell)($this->lamp, 3);
    $this->shop->adjustStock($this->lamp->id, 2.5, 'adjustment_in', 'Retrouvées en réserve');
    $this->shop->adjustStock($this->lamp->id, -4, 'transfer_out', 'Vers le dépôt');
    $this->depot->adjustStock($this->lamp->id, 4, 'transfer_in', 'De la boutique');

    $text = ($this->pdf)('reports.stock-movements', ['start_date' => '2026-06-17', 'end_date' => '2026-06-17']);
    expect($text)->toContain('MOUVEMENTS DE STOCK')->toContain('17/06/2026 00:30 Lampe Vente Boutique Centre -3 7')
        ->toContain('Retrouvées en réserve')->toContain('+2,5')->toContain('+4 / -4')
        ->and(($this->pdf)('reports.stock-movements', ['start_date' => '2026-06-16', 'end_date' => '2026-06-16']))->toContain('Aucun mouvement de stock')
        ->and(($this->pdf)('reports.stock-movements', ['start_date' => '2026-06-17', 'end_date' => '2026-06-17', 'warehouse_id' => $this->depot->id]))
        ->toContain('Dépôt Akpakpa')->not->toContain('Vente');

    Livewire::test(ReportsCenter::class)->assertSee('Mouvements de stock')->call('downloadStockMovements')->assertHasNoErrors();
});

it('ne réécrit pas la liste des polices, suivie par git', function () {
    $file = storage_path('fonts/installed-fonts.json');
    $before = file_get_contents($file);
    $pdf = $this->get(route('reports.stock-status', ['companyId' => $this->company->id]))->assertOk()->getContent();

    expect(file_get_contents($file))->toBe($before)->and($pdf)->toContain('Inter');
});

it('rappelle le jour en haut de page quand la journée continue', function () {
    foreach (range(1, 60) as $i) {
        $this->shop->adjustStock($this->lamp->id, 1, 'adjustment_in', "Lot {$i}");
    }
    $pages = PdfText::pages($this->get(route('reports.stock-movements', ['companyId' => $this->company->id]))->assertOk()->getContent());

    expect(count($pages))->toBeGreaterThan(1)->and($pages[1])->toContain('15/06/2026 (suite)');
});

it('tient avec plusieurs milliers de ventes', function () {
    $sale = ($this->sell)($this->lamp);
    $row = collect((array) DB::table('sales')->find($sale->id))->except('id')->all();
    $rows = [];
    for ($i = 2; $i <= 3000; $i++) {
        $rows[] = ['invoice_number' => sprintf('FAC-2026-%05d', $i), 'security_hash' => null, 'previous_hash' => null] + $row;
    }
    $rows = array_map(fn ($r) => array_intersect_key($r, $row), $rows);
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('sales')->insert($chunk);
    }

    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $response = $this->get(route('reports.sales-journal', ['companyId' => $this->company->id]))->assertOk();
    $used = (memory_get_peak_usage() - $before) / 1048576;

    $pages = PdfText::pages($response->getContent());
    expect($used)->toBeLessThan(100)
        ->and(count($pages))->toBeGreaterThan(40)
        ->and(implode(' ', $pages))->toContain('FAC-2026-00002')->toContain('FAC-2026-03000')->toContain('5 310 000')
        // L'en-tête du tableau est répété et chaque page est numérotée
        ->and($pages[20])->toContain('N° FACTURE')->toContain('Page 21 / ' . count($pages));
});

it('donne la même identité à tous les rapports', function (string $view) {
    $source = file_get_contents(resource_path("views/reports/{$view}.blade.php"));

    expect($source)->toStartWith("@extends('reports.layout'")
        ->not->toContain('<style')->not->toMatch('/#[0-9a-f]{6}\b/i')
        // Emojis : illisibles dans les polices des PDF
        ->not->toMatch('/[\x{2600}-\x{27BF}\x{1F000}-\x{1FAFF}]/u');
})->with(fn () => array_map(
    fn ($file) => basename($file, '.blade.php'),
    array_filter(glob(__DIR__ . '/../../resources/views/reports/*.blade.php'), fn ($file) => ! str_ends_with($file, 'layout.blade.php')),
));

it('écrit l’en-tête et le pied de page sur chaque rapport', function (string $route) {
    ($this->sell)($this->lamp);

    expect(($this->pdf)($route))->toContain('Boutique Test')->toContain('3201900000000')->toContain('Tél : 0197000000')
        ->toContain('Généré le 15/06/2026 à 11:00')->toContain('Document interne')->toContain('Page 1 / 1');
})->with(['reports.financial', 'reports.sales-journal', 'reports.purchases-journal', 'reports.vat-report', 'reports.profit', 'reports.stock-status', 'reports.stock-movements']);

it('garde les aperçus à l’écran', function () {
    ($this->sell)($this->lamp);

    $this->get(route('reports.stock-status.preview', ['companyId' => $this->company->id]))->assertOk()->assertSee('ÉTAT DES STOCKS')->assertSee('Lampe')->assertSee('Boutique Centre');
    $this->get(route('reports.financial.preview', ['companyId' => $this->company->id]))->assertOk()->assertSee("SYNTHÈSE D'ACTIVITÉ");
});
