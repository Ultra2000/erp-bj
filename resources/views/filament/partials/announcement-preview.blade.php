<div>
    @include('filament.partials.announcement-assets')
    @include('filament.partials.announcement-card', ['name' => 'Awa', 'company' => 'Boutique Awa', 'click' => null])
    @if ($style === 'fete')
        <button type="button" x-data x-on:click="window.frecorpParty()" style="margin-top: .75rem; font-size: .875rem; font-weight: 600; text-decoration: underline;">Voir les confettis</button>
    @endif
</div>
