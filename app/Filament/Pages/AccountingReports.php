<?php

namespace App\Filament\Pages;

use App\Services\ActivityReportService;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Filament\Facades\Filament;
use Filament\Actions\Action;
use Barryvdh\DomPDF\Facade\Pdf;

class AccountingReports extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-document-chart-bar';
    protected static ?string $navigationGroup = 'Comptabilité';
    protected static ?string $title = 'Rapports & TVA';
    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.accounting-reports';

    protected static function isCashierUser(): bool
    {
        $user = auth()->user();
        return $user && !$user->is_super_admin && !$user->isAdmin() && ($user->isCashier() || $user->isTontinier());
    }

    public static function shouldRegisterNavigation(): bool
    {
        if (static::isCashierUser()) {
            return false;
        }
        return \Filament\Facades\Filament::getTenant()?->isModuleEnabled('accounting') ?? false;
    }

    public static function canAccess(): bool
    {
        if (static::isCashierUser()) {
            return false;
        }
        return \Filament\Facades\Filament::getTenant()?->isModuleEnabled('accounting') ?? false;
    }

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'period' => 'month',
            'start_date' => Carbon::now()->startOfMonth()->format('Y-m-d'),
            'end_date' => Carbon::now()->endOfMonth()->format('Y-m-d'),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Période')
                    ->schema([
                        Select::make('period')
                            ->label('Période prédéfinie')
                            ->options([
                                'month' => 'Mois en cours',
                                'quarter' => 'Trimestre en cours',
                                'year' => 'Année en cours',
                                'custom' => 'Personnalisée',
                            ])
                            ->default('month')
                            ->live()
                            ->afterStateUpdated(fn ($state) => $this->updatePeriod($state)),
                        DatePicker::make('start_date')
                            ->label('Date de début')
                            ->required()
                            ->visible(fn ($get) => $get('period') === 'custom'),
                        DatePicker::make('end_date')
                            ->label('Date de fin')
                            ->required()
                            ->visible(fn ($get) => $get('period') === 'custom'),
                    ])->columns(3),
            ])
            ->statePath('data');
    }

    public function updatePeriod(?string $period): void
    {
        if (!$period) {
            return;
        }

        switch ($period) {
            case 'month':
                $this->data['start_date'] = Carbon::now()->startOfMonth()->format('Y-m-d');
                $this->data['end_date'] = Carbon::now()->endOfMonth()->format('Y-m-d');
                break;
            case 'quarter':
                $this->data['start_date'] = Carbon::now()->startOfQuarter()->format('Y-m-d');
                $this->data['end_date'] = Carbon::now()->endOfQuarter()->format('Y-m-d');
                break;
            case 'year':
                $this->data['start_date'] = Carbon::now()->startOfYear()->format('Y-m-d');
                $this->data['end_date'] = Carbon::now()->endOfYear()->format('Y-m-d');
                break;
        }
    }

    protected function report(): ActivityReportService
    {
        return new ActivityReportService(
            (int) Filament::getTenant()?->id,
            Carbon::parse($this->data['start_date'])->toDateString(),
            Carbon::parse($this->data['end_date'])->toDateString(),
        );
    }

    public function getReportData()
    {
        $report = $this->report();

        // Ventes nettes des avoirs, tous modes de paiement confondus
        $sales = $report->salesTotals();
        $purchases = $report->purchasesTotals();
        $expenses = $report->expensesTotal();
        $byMethod = $report->salesByPayment()->pluck('total', 'payment_method');

        $cash = (float) ($byMethod['cash'] ?? 0);
        $mobile = (float) ($byMethod['mobile_money'] ?? 0);
        $bank = (float) $byMethod->only(['card', 'transfer', 'bank_transfer', 'check'])->sum();

        $vatToPay = $sales['total_tva'] - $purchases['total_tva'];

        return [
            'cash_income' => $cash,
            'mobile_income' => $mobile,
            'income' => $bank,
            // Tout le reste (mixte, crédit, épargne…) : la somme des cartes = total des ventes
            'other_income' => $sales['total_ttc'] - $cash - $mobile - $bank,
            'total_revenue' => $sales['total_ttc'],
            'credit_notes_count' => $sales['credit_notes_count'],
            'credit_notes_ttc' => $sales['credit_notes_ttc'],
            'expenses' => $purchases['total_ttc'],
            'other_expenses' => $expenses,
            'balance' => $sales['total_ttc'] - $purchases['total_ttc'] - $expenses,
            // Données ventes
            'sales_ht' => $sales['total_ht'],
            'sales_ttc' => $sales['total_ttc'],
            'vat_collected' => $sales['total_tva'],
            // Données achats
            'purchases_ht' => $purchases['total_ht'],
            'purchases_ttc' => $purchases['total_ttc'],
            'vat_deductible' => $purchases['total_tva'],
            // Solde TVA
            'vat_to_pay' => $vatToPay,
            'vat_status' => $vatToPay >= 0 ? 'à_reverser' : 'crédit',
        ];
    }

    /**
     * Ventilation TVA Collectée par taux
     */
    public function getVatCollectedBreakdown(): array
    {
        return $this->report()->vatCollected();
    }

    /**
     * Ventilation TVA Déductible par taux
     */
    public function getVatDeductibleBreakdown(): array
    {
        return $this->report()->vatDeductible();
    }

    public function getCurrency(): string
    {
        return Filament::getTenant()->currency ?? 'XOF';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_pdf')
                ->label('Exporter PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->action(function () {
                    $data = [
                        'company' => Filament::getTenant(),
                        'period' => [
                            'start' => Carbon::parse($this->data['start_date'])->translatedFormat('d F Y'),
                            'end' => Carbon::parse($this->data['end_date'])->translatedFormat('d F Y'),
                        ],
                        'report' => $this->getReportData(),
                        'collected' => $this->getVatCollectedBreakdown(),
                        'deductible' => $this->getVatDeductibleBreakdown(),
                        'currency' => $this->getCurrency(),
                    ];
                    
                    $pdf = Pdf::loadView('reports.vat-report', $data);
                    
                    return response()->streamDownload(
                        fn () => print($pdf->output()),
                        'rapport-tva-' . $this->data['start_date'] . '-' . $this->data['end_date'] . '.pdf'
                    );
                }),
        ];
    }
}

