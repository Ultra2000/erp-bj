<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\Warehouse;

/*
 * Ticket de caisse : les lignes du bas s'additionnent toujours jusqu'au total payé.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Awa', 'slug' => 'boutique-awa', 'currency' => 'XOF', 'is_active' => true]);
    $admin = User::factory()->create();
    $admin->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->attach($admin->id);
    $this->actingAs($admin);
    $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam']);
    $this->product = Product::create(['company_id' => $this->company->id, 'name' => 'Lampe', 'price' => 2500, 'stock' => 50, 'unit' => 'pièce', 'vat_rate_sale' => 18]);

    // Lignes du bas du ticket : libellé => montant
    $this->ticket = function (array $sale, array $line = [], array $aib = []): array {
        $sale = Sale::create($sale + [
            'company_id' => $this->company->id, 'warehouse_id' => Warehouse::getDefault($this->company->id)->id, 'customer_id' => $this->customer->id,
            'type' => 'invoice', 'status' => 'pending', 'payment_method' => 'cash',
        ]);
        $sale->items()->create($line + ['product_id' => $this->product->id, 'quantity' => 3, 'unit_price' => 2500, 'vat_rate' => 18]);
        $sale->refresh()->forceFill($aib)->saveQuietly();
        $html = $this->get(route('sales.receipt', $sale->id))->assertOk()->getContent();
        preg_match_all('#<div class="total-row[^"]*">\s*<span>([^<]*)</span>\s*<span>(-?[\d ]+) FCFA</span>#u', $html, $rows, PREG_SET_ORDER);

        return collect($rows)->mapWithKeys(fn ($row) => [html_entity_decode(trim($row[1])) => (int) str_replace(' ', '', $row[2])])
            ->except(['Montant payé'])->all();
    };
});

it('part du total avant remise et enlève la remise une seule fois', function () {
    // 7 500 HT + 1 350 de TVA = 8 850, moins 10 %
    expect(($this->ticket)(['discount_percent' => 10]))->toBe([
        'Total avant remise' => 8850, 'Remise (10%)' => -885, 'Total HT' => 6750, 'TVA' => 1215, 'TOTAL TTC' => 7965, 'RESTE À PAYER' => 7965,
    ]);
});

it('tombe juste au franc près avec une remise saisie en montant', function (int $discount) {
    $rows = ($this->ticket)(['discount_percent' => round($discount / 8850 * 100, 6)]);
    $label = array_keys($rows)[1];

    expect($rows['TOTAL TTC'])->toBe(8850 - $discount)
        ->and($rows['Total avant remise'] + $rows[$label])->toBe($rows['TOTAL TTC'])
        ->and($rows['Total HT'] + $rows['TVA'])->toBe($rows['TOTAL TTC']);
})->with([850, 333, 1, 4999, 8849]);

it('reste simple sans remise', function () {
    expect(($this->ticket)([]))->toBe(['Total HT' => 7500, 'TVA' => 1350, 'TOTAL TTC' => 8850, 'RESTE À PAYER' => 8850]);
});

it('montre la taxe spécifique, puis l’AIB après le total', function () {
    expect(($this->ticket)(['discount_percent' => 10], ['tax_specific_amount' => 50, 'tax_specific_label' => 'Taxe boisson'], ['aib_rate' => 'A', 'aib_amount' => 68]))->toBe([
        'Total avant remise' => 8850, 'Remise (10%)' => -885, 'Total HT' => 6750, 'TVA' => 1215, 'Taxe boisson' => 150,
        'TOTAL TTC' => 8115, 'AIB (1%)' => 68, 'NET À PAYER' => 8183, 'RESTE À PAYER' => 8183,
    ]);
});
