{{-- Masqué quand il n'y a rien : un bloc vide laisserait un trou en haut de la page --}}
<div @if ($announcements->isEmpty()) style="display: none;" @endif>
    @if ($announcements->isNotEmpty())
        @include('filament.partials.announcement-assets')
        <div style="display: grid; gap: 1rem;" @if ($party) x-data x-init="$nextTick(() => window.frecorpParty && window.frecorpParty())" @endif>
            @foreach ($announcements as $announcement)
                <div wire:key="announcement-{{ $announcement->id }}">
                    @include('filament.partials.announcement-card', [
                        'style' => $announcement->style,
                        'title' => $announcement->title,
                        'message' => $announcement->message,
                        'button' => $announcement->button_label,
                        'name' => auth()->user()->name,
                        'company' => filament()->getTenant()->name,
                        'click' => "close({$announcement->id})",
                    ])
                </div>
            @endforeach
        </div>
    @endif
</div>
