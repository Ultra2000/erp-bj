<?php

use App\Filament\Resources\QuoteResource;
use App\Filament\Resources\QuoteResource\Pages\CreateQuote;
use App\Filament\Resources\QuoteResource\Pages\EditQuote;
use App\Filament\Resources\QuoteResource\Pages\ListQuotes;
use App\Filament\Resources\SaleResource;
use App\Filament\Resources\SaleResource\Pages\EditSale;
use App\Mail\QuoteMail;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Quote;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use App\Models\Warehouse;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Awa', 'slug' => 'boutique-awa', 'currency' => 'XOF', 'is_active' => true, 'registration_number' => '3201900000001']);
    $this->admin = User::factory()->create(['name' => 'Awa']);
    $this->admin->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->attach($this->admin->id);
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam', 'email' => 'mariam@example.test', 'phone' => '+229 01 97 00 00 00']);
    $this->rice = Product::create(['company_id' => $this->company->id, 'name' => 'Riz', 'price' => 4000, 'stock' => 50, 'unit' => 'sac', 'vat_rate_sale' => 0]);
    $this->tv = Product::create(['company_id' => $this->company->id, 'name' => 'Télé', 'price' => 1000, 'stock' => 50, 'unit' => 'pièce', 'vat_rate_sale' => 18, 'prices_include_vat' => true]);

    $this->line = fn (?Product $product, float $price, array $extra = []) => [
        'product_id' => $product?->id, 'description' => $product?->name ?? 'Livraison', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 0, ...$extra,
    ];
    $this->quote = function (array $lines, array $data = []): Quote {
        $quote = Quote::create([
            'company_id' => $this->company->id, 'customer_id' => $this->customer->id, 'user_id' => $this->admin->id,
            'quote_date' => now(), 'valid_until' => now()->addDays(30), 'status' => 'draft', ...$data,
        ]);
        $quote->items()->createMany($lines);

        return $quote->fresh();
    };
    // Remplit le formulaire de création, ligne par ligne, comme à l'écran
    $this->fill = function (array $lines, array $data = []) {
        $page = Livewire::test(CreateQuote::class)->fillForm(['customer_id' => $this->customer->id, ...$data]);
        $key = array_key_first($page->get('data.items'));
        foreach ($lines as $field => $value) {
            $page->set("data.items.{$key}.{$field}", $value);
        }

        return $page;
    };
    $this->loginWith = function (array $rights, ?Warehouse $warehouse = null): void {
        $user = User::factory()->create();
        $this->company->users()->attach($user->id);
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Essai', 'slug' => 'essai']);
        foreach ($rights as $right) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $right], ['name' => $right, 'module' => 'x', 'action' => 'x'])->id);
        }
        $user->roles()->attach($role->id, ['company_id' => $this->company->id]);
        if ($warehouse) {
            $user->warehouses()->attach($warehouse->id);
        }
        $this->actingAs($user->fresh());
    };
    $this->text = fn (string $html) => preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('/<style.*?<\/style>/s', '', $html))));
});

it('reprend le prix TTC de la boutique sans compter la TVA deux fois', function () {
    ($this->fill)(['product_id' => $this->tv->id, 'quantity' => 3])->assertSee('3 000 FCFA')->call('create')->assertHasNoFormErrors();
    $quote = Quote::sole();
    expect([(float) $quote->total_ht, (float) $quote->total_vat, (float) $quote->total])->toBe([2542.0, 458.0, 3000.0]);
});

it('ne met pas de TVA d’office sur une ligne libre', function () {
    ($this->fill)(['description' => 'Livraison', 'unit_price' => 5000])->call('create')->assertHasNoFormErrors();
    expect((float) Quote::sole()->total)->toBe(5000.0);
});

it('suit le calcul de la facture DGI quand e-MCeF est activé', function () {
    $this->company->update(['emcef_enabled' => true]);
    ($this->fill)(['product_id' => $this->tv->id, 'quantity' => 3])->call('create')->assertHasNoFormErrors();
    $quote = Quote::sole();
    expect((float) $quote->total)->toBe(2998.0)->and($quote->items->sole()->vat_category)->toBe('A');

    $quote->accept();
    expect($quote->convertToSale()->total)->toBe(2998);
});

it('recalcule le total quand on change seulement la remise', function () {
    ($this->fill)(['product_id' => $this->rice->id], ['discount_amount' => 1000])->call('create')->assertHasNoFormErrors();
    $quote = Quote::sole();
    expect((float) $quote->total)->toBe(3000.0);

    Livewire::test(EditQuote::class, ['record' => $quote->id])->fillForm(['discount_amount' => 500])->call('save')->assertHasNoFormErrors();
    expect((float) $quote->fresh()->total)->toBe(3500.0)->and((float) $quote->fresh()->discount_amount)->toBe(500.0);
});

it('refuse un devis sans client, un prix négatif ou une remise trop grande', function () {
    $page = ($this->fill)(['product_id' => $this->rice->id, 'unit_price' => -5, 'discount_percent' => 150], ['customer_id' => null, 'discount_amount' => 9000]);
    $key = array_key_first($page->get('data.items'));
    $page->call('create')->assertHasFormErrors(['customer_id', "items.{$key}.unit_price", "items.{$key}.discount_percent", 'discount_amount']);
    ($this->fill)(['unit_price' => 5000])->call('create')->assertHasErrors();
    expect(Quote::count())->toBe(0);
});

it('envoie l’e-mail au nom de la boutique, avec le devis joint', function () {
    Mail::fake();
    $quote = ($this->quote)([($this->line)($this->rice, 4000)]);
    Livewire::test(ListQuotes::class)->callTableAction('send', $quote, ['message' => 'Merci'])->assertNotified('Devis envoyé');

    Mail::assertSent(QuoteMail::class, function (QuoteMail $mail) {
        return $mail->hasTo('mariam@example.test') && str_contains($mail->envelope()->subject, 'Boutique Awa')
            && str_contains($mail->render(), $mail->quote->getPublicUrl()) && count($mail->attachments()) === 1;
    });
    expect($quote->fresh()->status)->toBe('sent');
});

it('garde le devis en brouillon si l’e-mail ne part pas', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('Serveur de messagerie absent'));
    $quote = ($this->quote)([($this->line)($this->rice, 4000)]);
    Livewire::test(ListQuotes::class)->callTableAction('send', $quote, [])->assertNotified('E-mail non envoyé');
    expect($quote->fresh()->status)->toBe('draft');
});

it('donne au client un lien où il voit le devis et peut accepter', function () {
    $quote = ($this->quote)([($this->line)($this->rice, 4000, ['quantity' => 1.5])], ['notes' => 'Client difficile']);
    Livewire::test(ListQuotes::class)->mountTableAction('share', $quote)
        ->assertSee($quote->fresh()->getPublicUrl())->assertSeeHtml('https://wa.me/2290197000000?text=');
    $quote->refresh();
    expect($quote->status)->toBe('sent');

    $page = $this->get($quote->getPublicUrl())->assertOk()->assertSee('Accepter ce devis')->assertDontSee('Client difficile')->assertDontSee('GestStock');
    expect(($this->text)($page->getContent()))->toContain('Boutique Awa')->toContain('Riz 1,5 × 4 000 FCFA')->toContain('6 000 FCFA');

    $this->post(route('public.quote.accept', $quote->public_token))->assertRedirect($quote->getPublicUrl());
    expect($quote->fresh()->status)->toBe('accepted')
        ->and(QuoteResource::getNavigationBadge())->toBe('1');

    // Une deuxième réponse ne change rien et n'affiche pas d'erreur
    $this->post(route('public.quote.reject', $quote->public_token))->assertRedirect($quote->getPublicUrl());
    expect($quote->fresh()->status)->toBe('accepted');
});

it('n’accepte plus un devis dont la date est passée', function () {
    $quote = ($this->quote)([($this->line)($this->rice, 4000)], ['status' => 'sent', 'public_token' => 'essai', 'quote_date' => now()->subDays(30), 'valid_until' => now()->subDays(3)]);
    $this->get('/view/quote/essai')->assertOk()->assertSee('a expiré')->assertDontSee('Accepter ce devis');
    $this->post('/view/quote/essai/accept')->assertRedirect();
    expect($quote->fresh()->status)->toBe('sent');
    Livewire::test(ListQuotes::class)->assertSee('Expiré')->assertTableActionHidden('share', $quote)
        ->filterTable('status', 'expired')->assertCanSeeTableRecords([$quote])
        ->filterTable('status', 'sent')->assertCanNotSeeTableRecords([$quote]);

    // La date prolongée suffit à le rouvrir
    $quote->update(['valid_until' => now()->addDays(5)]);
    $this->get('/view/quote/essai')->assertSee('Accepter ce devis');
});

it('transforme le devis en vente au même total, remise et TVA comprises', function () {
    $quote = ($this->quote)([
        ($this->line)($this->tv, 847.46, ['quantity' => 3, 'vat_rate' => 18]),
        ($this->line)($this->rice, 3333, ['quantity' => 7, 'discount_percent' => 5]),
    ], ['status' => 'accepted', 'discount_amount' => 777]);
    Livewire::test(ListQuotes::class)->callTableAction('convert', $quote)->assertNotified('Vente créée');

    $sale = Sale::sole();
    expect((float) $sale->total)->toBe((float) $quote->total)->and($quote->fresh()->status)->toBe('converted')
        ->and(QuoteResource::getNavigationBadge())->toBeNull();

    // Enregistrer puis terminer la vente ne change pas le total
    Livewire::test(EditSale::class, ['record' => $sale->id])->call('save')->assertHasNoFormErrors();
    expect((float) $sale->fresh()->total)->toBe((float) $quote->total);
    Livewire::test(EditSale::class, ['record' => $sale->id])->fillForm(['status' => 'completed'])->call('save')->assertHasNoFormErrors();
    expect((float) $sale->fresh()->total)->toBe((float) $quote->total)->and($sale->warehouse->getProductStock($this->rice->id))->toBe(43.0);

    // L'aperçu dit la vérité sur le paiement
    expect(($this->text)($this->get(route('sales.invoice.preview', $sale))->getContent()))->toContain('Non payée')->not->toContain(' Payée ');

    // Avec une remise, les lignes de la facture s'additionnent : 24 387 = HT + TVA
    $data = ['sale' => $sale->fresh()->load('items.product', 'customer', 'warehouse', 'payments'), 'company' => $this->company];
    foreach ([$this->get(route('sales.invoice.preview', $sale))->getContent(), view('sales.invoice-pdf', $data)->render()] as $html) {
        expect(($this->text)($html))->toContain('Total avant remise 25 164,00 XOF')->toContain('- 777,00 XOF Total HT 23 943,')->toContain('443,')->toContain('Mode: Espèces');
    }
});

it('garde la remise du devis quand on modifie la vente', function () {
    $sale = ($this->quote)([($this->line)($this->rice, 4000, ['quantity' => 20])], ['status' => 'accepted', 'discount_amount' => 2000])->convertToSale();
    $page = Livewire::test(EditSale::class, ['record' => $sale->id])->assertSee('78 000 XOF');
    expect((float) $page->get('data.discount_amount_input'))->toBe(2000.0);

    $line = array_key_first($page->get('data.items'));
    $page->set("data.items.{$line}.quantity", 10)->assertSee('38 000 XOF')->call('save')->assertHasNoFormErrors();
    expect((float) $sale->fresh()->total)->toBe(38000.0);

    // Remise enlevée : elle disparaît aussi du total enregistré
    Livewire::test(EditSale::class, ['record' => $sale->id])->set('data.discount_amount_input', 0)->call('save')->assertHasNoFormErrors();
    expect((float) $sale->fresh()->total)->toBe(40000.0);
});

it('garde le prix du devis quand on change la quantité de la vente', function () {
    // Riz négocié à 3 500 F, télé à 1 000 F TTC, huile au prix normal malgré un prix de gros
    $oil = Product::create(['company_id' => $this->company->id, 'name' => 'Huile', 'price' => 1200, 'stock' => 50, 'unit' => 'bidon', 'vat_rate_sale' => 0, 'wholesale_price' => 1000, 'wholesale_price_ht' => 1000, 'min_wholesale_qty' => 10]);
    $sale = ($this->quote)([
        ($this->line)($this->rice, 3500, ['quantity' => 20]),
        ($this->line)($this->tv, 847.46, ['quantity' => 3, 'vat_rate' => 18]),
        ($this->line)($oil, 1200, ['quantity' => 2]),
    ], ['status' => 'accepted'])->convertToSale();

    $page = Livewire::test(EditSale::class, ['record' => $sale->id])->assertSee('75 400 XOF');
    foreach (array_combine(array_keys($page->get('data.items')), [10, 5, 12]) as $key => $quantity) {
        $page->set("data.items.{$key}.quantity", $quantity);
    }
    expect(collect($page->get('data.items'))->map(fn ($line) => (float) $line['unit_price'])->values()->all())->toBe([3500.0, 847.0, 1200.0]);
    // 35 000 + 5 000 + 14 400, à l'écran comme sur la facture
    $page->assertSee('54 400 XOF')->fillForm(['status' => 'completed'])->call('save')->assertHasNoFormErrors();
    expect((float) $sale->fresh()->total)->toBe(54400.0);
});

it('demande un produit pour une ligne libre au lieu de planter', function () {
    $quote = ($this->quote)([($this->line)($this->rice, 4000), ($this->line)(null, 5000)], ['status' => 'accepted']);
    Livewire::test(ListQuotes::class)->callTableAction('convert', $quote)->assertNotified('Il manque un produit');
    expect(Sale::count())->toBe(0)->and($quote->fresh()->status)->toBe('accepted');
});

it('verrouille un devis converti tant que sa vente existe', function () {
    $quote = ($this->quote)([($this->line)($this->rice, 4000)], ['status' => 'accepted']);
    $sale = $quote->convertToSale();
    expect($quote->convertToSale())->toBeNull()->and(Sale::count())->toBe(1)
        ->and(QuoteResource::canEdit($quote))->toBeFalse()->and(QuoteResource::canDelete($quote))->toBeFalse()
        ->and($quote->delete())->toBeFalse();

    $sale->delete();
    expect(QuoteResource::canEdit($quote))->toBeTrue();
});

it('réserve le suivi du devis à ceux qui en ont le droit', function (array $rights, bool $followUp, bool $convert) {
    $sent = ($this->quote)([($this->line)($this->rice, 4000)], ['status' => 'sent']);
    $accepted = ($this->quote)([($this->line)($this->rice, 4000)], ['status' => 'accepted']);
    ($this->loginWith)(['quotes.view', ...$rights]);

    $check = fn (bool $visible) => $visible ? 'assertTableActionVisible' : 'assertTableActionHidden';
    $list = Livewire::test(ListQuotes::class);
    foreach (['share', 'send', 'accept', 'reject'] as $action) {
        $list->{$check($followUp)}($action, $sent);
    }
    $list->{$check(in_array('quotes.create', $rights, true))}('duplicate', $sent)->{$check($convert)}('convert', $accepted);
    expect(QuoteResource::canEdit($sent))->toBe(in_array('quotes.edit', $rights, true))
        ->and(QuoteResource::canDelete($sent))->toBeFalse();
})->with([
    'lecture seule' => [[], false, false],
    'créer des devis et des ventes' => [['quotes.create', 'sales.create'], true, true],
    'modifier des devis' => [['quotes.edit'], true, false],
]);

it('crée la vente dans la boutique du vendeur et lui montre une page qui s’ouvre', function (array $rights, ?string $page) {
    $shop = Warehouse::create(['company_id' => $this->company->id, 'code' => 'MAR', 'name' => 'Marché', 'type' => 'store', 'is_active' => true]);
    $quote = ($this->quote)([($this->line)($this->rice, 4000)], ['status' => 'accepted']);
    ($this->loginWith)(['quotes.view', 'quotes.create', 'sales.create', ...$rights], $page ? $shop : null);

    $list = Livewire::test(ListQuotes::class)->callTableAction('convert', $quote)->assertNotified('Vente créée');
    $sale = Sale::withoutGlobalScopes()->sole();
    if ($page) {
        $list->assertRedirect(SaleResource::getUrl($page, ['record' => $sale]));
        $this->get(SaleResource::getUrl($page, ['record' => $sale]))->assertOk();
        expect($sale->warehouse_id)->toBe($shop->id);
    } else {
        $list->assertNoRedirect();
    }
})->with([
    'vendeur' => [['sales.view'], 'view'],
    'responsable' => [['sales.view', 'sales.edit'], 'edit'],
    'sans boutique' => [['sales.view'], null],
]);

it('imprime un devis juste, sans les notes internes ni numéro français', function () {
    $quote = ($this->quote)([($this->line)($this->rice, 4000, ['quantity' => 2]), ($this->line)($this->tv, 100000, ['vat_rate' => 18])], ['discount_amount' => 1000, 'notes' => 'Marge faible']);
    $text = ($this->text)(view('pdf.quote', ['quote' => $quote, 'settings' => $this->company])->render());
    expect($text)->toContain('Total avant remise 126 000 FCFA Remise - 1 000 FCFA Total HT 107 143 FCFA TVA 17 857 FCFA TOTAL TTC 125 000 FCFA')
        ->toContain('IFU : 3201900000001')->not->toContain('SIRET')->not->toContain('Marge faible')->not->toContain('Brouillon');

    // Ancien devis enregistré sans client
    $quote->update(['customer_id' => null]);
    $this->get(route('quotes.pdf', $quote))->assertOk();
});
