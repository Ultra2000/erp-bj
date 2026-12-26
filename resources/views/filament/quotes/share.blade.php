@php
    $url = $quote->getPublicUrl();
    $message = 'Bonjour' . ($quote->customer ? ' ' . $quote->customer->name : '') . ', voici le devis ' . $quote->quote_number
        . ' de ' . $quote->company->name . ' : ' . $quote->money($quote->total)
        . ', valable jusqu’au ' . $quote->valid_until->format('d/m/Y') . '. Pour le voir et répondre : ' . $url;
    // Numéro international seulement : sinon WhatsApp laisse choisir le contact
    $phone = preg_replace('/[\s.\-()]/', '', (string) $quote->customer?->phone);
    $phone = preg_match('/^(\+|00)\d{8,15}$/', $phone) ? preg_replace('/^(\+|00)/', '', $phone) : '';
@endphp
<div class="space-y-4" x-data="{ copied: false }">
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Votre client ouvre ce lien sur son téléphone, voit le devis et répond « J’accepte » ou « Je refuse ».
    </p>
    <input type="text" readonly value="{{ $url }}" x-ref="link" x-on:click="$el.select()" aria-label="Lien du devis"
        class="w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white">
    <div class="flex flex-wrap gap-3">
        <x-filament::button tag="a" target="_blank" rel="noopener" color="success" icon="heroicon-o-chat-bubble-left-right"
            href="https://wa.me/{{ $phone }}?text={{ rawurlencode($message) }}">
            Envoyer par WhatsApp
        </x-filament::button>
        <x-filament::button color="gray" icon="heroicon-o-clipboard-document"
            x-on:click="$refs.link.select(); (navigator.clipboard ? navigator.clipboard.writeText($refs.link.value) : Promise.resolve(document.execCommand('copy'))).then(() => { copied = true; setTimeout(() => copied = false, 2500) })">
            <span x-text="copied ? 'Lien copié' : 'Copier le lien'">Copier le lien</span>
        </x-filament::button>
    </div>
    <p class="text-sm text-gray-500 dark:text-gray-400">
        Le devis est maintenant « Envoyé » : le client peut répondre jusqu’au {{ $quote->valid_until->format('d/m/Y') }}.
    </p>
</div>
