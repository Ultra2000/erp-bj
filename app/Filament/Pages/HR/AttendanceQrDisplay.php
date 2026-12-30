<?php

namespace App\Filament\Pages\HR;

use App\Models\AttendanceQrToken;
use App\Models\Warehouse;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

class AttendanceQrDisplay extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-qr-code';
    protected static ?string $navigationLabel = 'QR Code Pointage';
    protected static ?string $navigationGroup = 'RH';
    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.h-r.attendance-qr-display';

    protected static function isCashierUser(): bool
    {
        $user = auth()->user();
        return $user && !$user->is_super_admin && !$user->isAdmin() && ($user->isTillStaff() || $user->isTontinier());
    }

    public static function shouldRegisterNavigation(): bool
    {
        if (static::isCashierUser()) {
            return false;
        }
        $tenant = \Filament\Facades\Filament::getTenant();
        if (!$tenant?->isModuleEnabled('hr')) {
            return false;
        }
        return auth()->user()?->isAdmin() || auth()->user()?->isManager();
    }

    public static function canAccess(): bool
    {
        if (! \App\Support\Modules::opens(static::class)) {
            return false;
        }

        if (static::isCashierUser()) {
            return false;
        }
        $tenant = \Filament\Facades\Filament::getTenant();
        if (!$tenant?->isModuleEnabled('hr')) {
            return false;
        }
        return auth()->user()?->isAdmin() || auth()->user()?->isManager();
    }

    public ?int $warehouseId = null;
    public ?Warehouse $selectedWarehouse = null;
    public array $warehouses = [];
    public ?AttendanceQrToken $currentToken = null;
    public ?string $qrContent = null;
    public int $refreshInterval = 300; // 5 minutes
    public int $tokenValidity = 5; // minutes

    public function mount(): void
    {
        // Charger les warehouses avec QR activé
        $this->warehouses = Warehouse::where('company_id', Filament::getTenant()?->id)
            ->where('is_active', true)
            ->where('requires_qr_check', true)
            ->get()
            ->toArray();

        // Sélectionner le premier par défaut
        if (count($this->warehouses) > 0) {
            $this->warehouseId = $this->warehouses[0]['id'];
            $this->selectWarehouse();
        }
    }

    public function getTitle(): string|Htmlable
    {
        return 'QR Code de Pointage';
    }

    public function selectWarehouse(): void
    {
        if (!$this->warehouseId) {
            $this->selectedWarehouse = null;
            $this->currentToken = null;
            $this->qrContent = null;
            return;
        }

        $this->selectedWarehouse = Warehouse::find($this->warehouseId);
        
        if ($this->selectedWarehouse) {
            $this->generateNewToken();
        }
    }

    public function generateNewToken(): void
    {
        if (!$this->selectedWarehouse) {
            return;
        }

        $this->currentToken = AttendanceQrToken::generateForWarehouse(
            $this->selectedWarehouse,
            $this->tokenValidity
        );

        $this->qrContent = $this->currentToken->getQrContent();
    }

    public function refreshToken(): void
    {
        $this->generateNewToken();
    }

    public function getExpiresInSeconds(): int
    {
        if (!$this->currentToken) {
            return 0;
        }

        return max(0, $this->currentToken->expires_at->diffInSeconds(now()));
    }
}
