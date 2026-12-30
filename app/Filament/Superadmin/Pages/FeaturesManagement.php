<?php

namespace App\Filament\Superadmin\Pages;

use App\Models\Company;
use App\Models\SystemSetting;
use App\Support\Modules;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * Allumer ou couper les modules : pour toutes les entreprises, ou pour une seule.
 * La liste des modules et des écrans qu'ils ferment est dans App\Support\Modules.
 */
class FeaturesManagement extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static ?string $navigationLabel = 'Modules';

    protected static ?string $title = 'Modules';

    protected static ?string $slug = 'features-management';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.superadmin.pages.features-management';

    public array $globalFeatures = [];

    public array $companyFeatures = [];

    /** Entreprise choisie ; vide = réglage pour toutes. Dans l'adresse, pour y venir depuis sa fiche. */
    #[Url(as: 'entreprise')]
    public ?string $selectedCompanyId = null;

    public string $tab = 'global';

    public static function getAvailableFeatures(): array
    {
        return Modules::all();
    }

    public function mount(): void
    {
        $this->globalFeatures = $this->complete(SystemSetting::read('global_features_settings'));

        if ($this->company()) {
            $this->tab = 'company';
            $this->loadCompanyFeatures();
        }
    }

    protected function company(): ?Company
    {
        return filled($this->selectedCompanyId) ? Company::find($this->selectedCompanyId) : null;
    }

    /** Un module jamais réglé est allumé ; une clé inconnue est ignorée. */
    protected function complete(array $modules): array
    {
        return collect(Modules::all())->map(fn ($module, string $key) => (bool) ($modules[$key] ?? true))->all();
    }

    protected function loadCompanyFeatures(): void
    {
        $this->companyFeatures = $this->complete($this->company()?->settings['modules'] ?? []);
    }

    public function updatedSelectedCompanyId(): void
    {
        $this->loadCompanyFeatures();
    }

    public function saveGlobalFeatures(): void
    {
        SystemSetting::write('global_features_settings', $this->complete($this->globalFeatures));

        Notification::make()->title('Réglage enregistré pour toutes les entreprises')->success()->send();
    }

    public function saveCompanyFeatures(): void
    {
        $company = $this->company();
        if (! $company) {
            Notification::make()->title('Choisissez d’abord une entreprise')->warning()->send();

            return;
        }

        // Seule la partie « modules » change : le reste des réglages est gardé
        $company->update(['settings' => ['modules' => $this->complete($this->companyFeatures)] + ($company->settings ?? [])]);

        Notification::make()->title('Modules de ' . $company->name . ' enregistrés')->success()->send();
    }

    public function setAll(string $scope, bool $enabled): void
    {
        $values = array_map(fn () => $enabled, Modules::all());
        $scope === 'global' ? $this->globalFeatures = $values : $this->companyFeatures = $values;
    }

    protected function getViewData(): array
    {
        return [
            'features' => Modules::all(),
            'categories' => Modules::categories(),
            'companies' => Company::orderBy('name')->pluck('name', 'id'),
        ];
    }
}
