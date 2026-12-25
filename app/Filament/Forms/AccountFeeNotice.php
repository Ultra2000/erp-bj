<?php

namespace App\Filament\Forms;

use App\Models\Customer;
use App\Support\SavingsOps;
use Closure;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Get;

/**
 * Rappel affiché dans un formulaire de dépôt quand c'est le premier du client :
 * les frais de tenue de compte sont à demander en plus. Invisible sinon.
 */
class AccountFeeNotice
{
    /** @param  Closure(Get): ?Customer  $customer */
    public static function make(string $currency, Closure $customer): Placeholder
    {
        $due = fn (Get $get): int => ($record = $customer($get)) ? SavingsOps::accountFeeDue($record) : 0;

        return Placeholder::make('account_fee')
            ->label('Premier dépôt : frais à demander en plus')
            ->visible(fn (Get $get) => $due($get) > 0)
            ->content(fn (Get $get) => number_format($due($get), 0, ',', ' ') . ' ' . $currency)
            ->helperText('Frais de tenue de compte, payés une seule fois. Ils ne sont pas ajoutés à l\'épargne du client.');
    }
}
