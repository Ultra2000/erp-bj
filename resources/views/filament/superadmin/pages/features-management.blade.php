<x-filament-panels::page>
    <x-filament::tabs>
        <x-filament::tabs.item :active="$tab === 'global'" wire:click="$set('tab', 'global')" icon="heroicon-o-globe-alt">
            Toutes les entreprises
        </x-filament::tabs.item>
        <x-filament::tabs.item :active="$tab === 'company'" wire:click="$set('tab', 'company')" icon="heroicon-o-building-office-2">
            Par entreprise
        </x-filament::tabs.item>
    </x-filament::tabs>

    @php
        $isGlobal = $tab === 'global';
        $scope = $isGlobal ? 'global' : 'company';
        $model = $isGlobal ? 'globalFeatures' : 'companyFeatures';
    @endphp

    <x-filament::section wire:key="modules-{{ $scope }}">
        <x-slot name="heading">{{ $isGlobal ? 'Modules pour toutes les entreprises' : 'Modules d’une entreprise' }}</x-slot>
        <x-slot name="description">
            @if($isGlobal)
                Un module coupé ici est fermé partout, même s’il est allumé dans une entreprise.
            @else
                Un module coupé ici est fermé pour cette entreprise seulement.
            @endif
            Ses données sont gardées et reviennent quand vous le rallumez.
        </x-slot>

        @unless($isGlobal)
            <div class="mb-6">
                <label for="entreprise" class="mb-2 block text-sm font-medium text-gray-700">Entreprise</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="entreprise" wire:model.live="selectedCompanyId">
                        <option value="">Choisir une entreprise</option>
                        @foreach($companies as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endunless

        @if($isGlobal || filled($selectedCompanyId))
            <div class="mb-4 flex gap-2">
                <x-filament::button color="gray" size="sm" wire:click="setAll('{{ $scope }}', true)">Tout allumer</x-filament::button>
                <x-filament::button color="gray" size="sm" wire:click="setAll('{{ $scope }}', false)">Tout couper</x-filament::button>
            </div>

            <div class="space-y-6">
                @foreach($categories as $categoryKey => $category)
                    <div class="rounded-xl border border-gray-200 p-4">
                        <h3 class="mb-4 flex items-center gap-2 font-semibold text-gray-900">
                            <x-filament::icon :icon="$category['icon']" class="h-5 w-5 text-gray-500" />
                            {{ $category['label'] }}
                        </h3>
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                            @foreach($features as $key => $feature)
                                @continue($feature['category'] !== $categoryKey)
                                <label class="flex cursor-pointer items-start gap-3 rounded-lg bg-gray-50 p-3" wire:key="{{ $scope }}-{{ $key }}">
                                    <x-filament::input.checkbox wire:model="{{ $model }}.{{ $key }}" class="mt-0.5" />
                                    <span class="min-w-0">
                                        <span class="block font-medium text-gray-900">{{ $feature['label'] }}</span>
                                        <span class="block text-xs text-gray-500">{{ $feature['description'] }}</span>
                                        @if(! $isGlobal && ! ($globalFeatures[$key] ?? true))
                                            <span class="block text-xs font-semibold" style="color:#b91c1c">Coupé pour toutes les entreprises</span>
                                        @endif
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="mt-6 flex justify-end border-t border-gray-200 pt-4">
                @if($isGlobal)
                    <x-filament::button wire:click="saveGlobalFeatures" wire:confirm="Appliquer ce réglage à toutes les entreprises ?" icon="heroicon-o-check">Enregistrer pour toutes</x-filament::button>
                @else
                    <x-filament::button wire:click="saveCompanyFeatures" icon="heroicon-o-check">Enregistrer pour cette entreprise</x-filament::button>
                @endif
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
