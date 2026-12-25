<?php

use App\Filament\Pages\TontineOverview;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\CustomerResource\RelationManagers\SavingsRelationManager;
use App\Filament\Resources\SaverResource\Pages\ListSavers;
use App\Filament\Resources\SavingsTransactionResource\Pages\ListSavingsTransactions;
use App\Models\Company;
use App\Models\Customer;
use App\Models\SavingsTransaction;
use App\Models\User;
use App\Support\SavingsCorrection;
use App\Support\SavingsStatement;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Une correction est tout ou rien, et les documents remis au client ne comptent
 * pas les mouvements annulés. Frais de tenue de compte : 2 000 F au premier dépôt.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true, 'tontine_fee' => 2000]);
    $user = User::factory()->create(['name' => 'Awa']);
    $user->forceFill(['is_super_admin' => true])->save();
    $this->company->users()->syncWithoutDetaching([$user->id]);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->company);

    $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Mariam', 'email' => 'mariam@example.test']);

    $this->deposit = function (int $amount): SavingsTransaction {
        Livewire::test(TontineOverview::class)
            ->callAction('deposit', ['customer_id' => $this->customer->id, 'amount' => $amount, 'payment_method' => 'cash'])
            ->assertHasNoActionErrors();

        return SavingsTransaction::where('type', 'deposit')->latest('id')->first();
    };
    $this->withdraw = function (int $amount): SavingsTransaction {
        Livewire::test(TontineOverview::class)
            ->callAction('withdraw', ['customer_id' => $this->customer->id, 'amount' => $amount])
            ->assertHasNoActionErrors();

        return SavingsTransaction::where('type', 'withdrawal')->latest('id')->first();
    };
    $this->correct = fn (SavingsTransaction $tx, int $amount) => Livewire::test(ListSavingsTransactions::class)
        ->callTableAction('corriger', $tx, ['amount' => $amount]);
    $this->balance = fn (): int => (int) $this->customer->fresh()->savings_balance;
    $this->statement = fn ($start = null, $end = null): array => SavingsStatement::build(
        $this->customer, $start ?? now()->startOfYear(), $end ?? now()->endOfDay(),
    );
});

it('ne touche à rien quand la correction d’un retrait est refusée', function () {
    ($this->deposit)(10000);
    $withdrawal = ($this->withdraw)(3000);

    ($this->correct)($withdrawal, 30000)->assertNotified('Correction impossible');

    expect(($this->balance)())->toBe(7000)
        ->and($withdrawal->fresh()->reversed_at)->toBeNull()
        ->and(SavingsTransaction::count())->toBe(3); // dépôt, frais, retrait

    ($this->correct)($withdrawal, 4000)->assertNotified('Montant corrigé');
    expect(($this->balance)())->toBe(6000);
});

it('corrige un dépôt déjà dépensé, sans jamais passer sous zéro', function () {
    $deposit = ($this->deposit)(10000);
    ($this->withdraw)(8000);

    ($this->correct)($deposit, 7000)->assertNotified('Correction impossible');
    expect(($this->balance)())->toBe(2000)->and($deposit->fresh()->reversed_at)->toBeNull();

    ($this->correct)($deposit, 12000)->assertNotified('Montant corrigé');
    expect(($this->balance)())->toBe(4000)
        ->and($deposit->fresh()->reversed_at)->not->toBeNull()
        ->and((int) SavingsTransaction::latest('id')->value('balance_after'))->toBe(4000);
});

it('n’applique pas deux fois la même correction', function () {
    $deposit = ($this->deposit)(10000);
    $stale = SavingsTransaction::find($deposit->id);

    SavingsCorrection::correctAmount($deposit, 9000);

    expect(fn () => SavingsCorrection::correctAmount($stale, 9000))->toThrow(RuntimeException::class, 'déjà été corrigé')
        ->and(fn () => SavingsCorrection::reverse($stale))->toThrow(RuntimeException::class, 'déjà été corrigé')
        ->and(($this->balance)())->toBe(9000);
});

it('refuse d’annuler un dépôt déjà dépensé', function () {
    $deposit = ($this->deposit)(10000);
    ($this->withdraw)(8000);

    Livewire::test(ListSavingsTransactions::class)->callTableAction('annuler', $deposit, [])->assertNotified('Annulation impossible');

    expect(($this->balance)())->toBe(2000)->and($deposit->fresh()->reversed_at)->toBeNull();
});

it('annonce les frais au premier dépôt et les écrit sur le reçu', function () {
    Livewire::test(TontineOverview::class)
        ->mountAction('deposit')
        ->setActionData(['customer_id' => $this->customer->id])
        ->assertSee('Premier dépôt : frais à demander en plus');
    Livewire::test(SavingsRelationManager::class, ['ownerRecord' => $this->customer, 'pageClass' => EditCustomer::class])
        ->mountTableAction('deposit')
        ->assertSee('Premier dépôt : frais à demander en plus');

    $first = ($this->deposit)(10000);
    expect(App\Support\SavingsOps::depositSummary($first, 'F'))->toContain('Nouveau solde : 10 000 F.')->toContain('À recevoir du client : 12 000 F');
    $this->get(route('savings.receipt', $first))->assertOk()
        ->assertSee('Frais de tenue de compte')->assertSee('TOTAL VERSÉ')->assertSee('12 000 FCFA');

    // Le deuxième dépôt ne coûte plus rien de plus
    Livewire::test(TontineOverview::class)
        ->mountAction('deposit')
        ->setActionData(['customer_id' => $this->customer->id])
        ->assertDontSee('Premier dépôt : frais à demander en plus');
    $second = ($this->deposit)(5000);
    expect(App\Support\SavingsOps::depositSummary($second, 'F'))->toBe('Nouveau solde : 15 000 F.');
    $this->get(route('savings.receipt', $second))->assertDontSee('TOTAL VERSÉ');

    // Le reçu du dépôt corrigé garde les frais du dépôt d'origine
    $this->get(route('savings.receipt', SavingsCorrection::correctAmount($first, 9000)))->assertSee('11 000 FCFA');
    expect(SavingsTransaction::where('type', 'fee')->count())->toBe(1);
});

it('ne met pas sur le reçu des frais régularisés plus tard, ni des frais à zéro', function () {
    $this->company->update(['tontine_fee' => 0]);
    $deposit = ($this->deposit)(10000);
    $this->customer->chargeAccountFee(2000, ['payment_method' => 'cash', 'notes' => 'Frais de tenue de compte (régularisation)']);

    $this->get(route('savings.receipt', $deposit))->assertOk()->assertDontSee('TOTAL VERSÉ');
});

it('ne compte pas les mouvements annulés dans le relevé et les PDF', function () {
    ($this->correct)(($this->deposit)(10000), 1000);
    $statement = ($this->statement)();

    expect($statement)->toMatchArray(['opening' => 0, 'deposits' => 1000, 'withdrawals' => 0, 'purchases' => 0, 'closing' => 1000])
        ->and($statement['movements']->pluck('history_label')->all())->toContain('Dépôt (annulé)', 'Ajustement (annulation)', 'Dépôt');
    $this->get(route('tontine.statement', $this->customer))->assertOk();

    $data = null;
    Illuminate\Support\Facades\View::composer('reports.savings-movements', function ($view) use (&$data) {
        $data = $view->getData();
    });
    $this->get(route('reports.savings-movements', ['company' => $this->company->id]))->assertOk();
    expect($data['deposits'])->toBe(1000);
});

it('garde un solde d’ouverture juste après la correction d’un ancien dépôt', function () {
    $old = ($this->deposit)(10000);
    $old->created_at = now()->subMonthsNoOverflow(2);
    $old->saveQuietly();
    $recent = ($this->deposit)(5000);
    $recent->created_at = now()->subMonthNoOverflow();
    $recent->saveQuietly();

    ($this->correct)($old, 9000);

    $month = now()->subMonthNoOverflow();
    expect(($this->statement)($month->copy()->startOfMonth(), $month->copy()->endOfMonth()))
        ->toMatchArray(['opening' => 9000, 'deposits' => 5000, 'closing' => 14000]);
    expect(($this->statement)(now()->startOfMonth()))->toMatchArray(['opening' => 14000, 'deposits' => 0, 'closing' => 14000]);
    expect(($this->balance)())->toBe(14000);
});

it('écrit « annulé » partout où les mouvements sont affichés', function () {
    ($this->correct)(($this->deposit)(10000), 9000);

    Livewire::test(TontineOverview::class)->assertSee('Dépôt (annulé)')
        ->mountAction('viewMovements', ['customer' => $this->customer->id])->assertSee('Dépôt (annulé)');
    Livewire::test(ListSavers::class)->mountTableAction('mouvements', $this->customer)->assertSee('Dépôt (annulé)');
    $this->get(route('tontine.export', ['company' => $this->company->id]))->assertOk();
});
