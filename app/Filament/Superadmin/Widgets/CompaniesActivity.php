<?php

namespace App\Filament\Superadmin\Widgets;

use App\Filament\Superadmin\Resources\CompanyResource;
use App\Models\Company;
use App\Models\Sale;
use App\Support\DateHelper;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Qui se sert de l'application, et qui a arrêté. */
class CompaniesActivity extends TableWidget
{
    protected int | string | array $columnSpan = 'full';

    protected static ?int $sort = 2;

    public function table(Table $table): Table
    {
        $sales = fn () => Sale::withoutGlobalScopes()->whereColumn('sales.company_id', 'companies.id');

        return $table
            ->heading('Activité des entreprises')
            ->query(Company::query()->withCount('users')->addSelect([
                'last_sale_at' => $sales()->selectRaw('max(created_at)'),
                'recent_sales' => $sales()->where('created_at', '>=', now()->subDays(30))->selectRaw('count(*)'),
            ]))
            ->defaultSort('last_sale_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Entreprise')->searchable()->weight('bold'),
                Tables\Columns\TextColumn::make('is_active')->label('État')->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? 'Active' : 'Suspendue')
                    ->color(fn (bool $state) => $state ? 'success' : 'danger'),
                Tables\Columns\TextColumn::make('users_count')->label('Utilisateurs')->alignCenter(),
                Tables\Columns\TextColumn::make('recent_sales')->label('Ventes sur 30 jours')->alignCenter()->sortable(),
                Tables\Columns\TextColumn::make('last_sale_at')->label('Dernière vente')->placeholder('Aucune')->sortable()
                    ->formatStateUsing(fn ($state) => DateHelper::fmt(\Illuminate\Support\Carbon::parse($state), 'd/m/Y H:i')),
            ])
            ->recordUrl(fn (Company $record) => CompanyResource::getUrl('edit', ['record' => $record]))
            ->paginated([10, 25, 50]);
    }
}
