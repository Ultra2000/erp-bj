{{-- Carte d'une annonce : la même sur le tableau de bord et dans l'aperçu de /system --}}
@php
    $read = fn (?string $text) => \App\Models\Announcement::personalize($text, $name, $company);
@endphp
<div class="fr-ann fr-ann-{{ array_key_exists((string) $style, \App\Models\Announcement::STYLES) ? $style : 'info' }}" role="status">
    @if ($style === 'fete')
        <div class="fr-ann-stars" aria-hidden="true">
            @foreach ([[4, 22, 0], [13, 72, 1.1], [27, 12, .5], [41, 84, 1.7], [56, 14, .9], [68, 78, .2], [79, 20, 1.4], [91, 62, .7]] as [$x, $y, $wait])
                <i style="left: {{ $x }}%; top: {{ $y }}%; animation-delay: {{ $wait }}s;"></i>
            @endforeach
        </div>
    @endif
    <div class="fr-ann-icon" aria-hidden="true">{{ ['fete' => '🎉', 'alerte' => '⚠️'][$style] ?? '📣' }}</div>
    <div class="fr-ann-body">
        <h2 class="fr-ann-title" data-text="{{ $read($title) }}">{{ $read($title) }}</h2>
        @if (filled($message))
            <p class="fr-ann-text">{{ $read($message) }}</p>
        @endif
    </div>
    <button type="button" class="fr-ann-btn" @if ($click) wire:click="{{ $click }}" wire:loading.attr="disabled" @endif>{{ filled($button) ? $button : 'J’ai compris' }}</button>
</div>
