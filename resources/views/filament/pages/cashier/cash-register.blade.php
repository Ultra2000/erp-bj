<x-filament-panels::page>
    @php
        $companyId = \Filament\Facades\Filament::getTenant()?->id;
        $user = auth()->user();
        $canSell = $user?->hasPermission('pos.sell') ?? false;
        $canCollect = $user?->hasPermission('pos.collect') ?? false;
        $canCreateCustomer = $canSell && ($user?->hasPermission('customers.create') ?? false);
    @endphp
    <style>
        .pos-tab-active-vente { background-color: #7c3aed !important; color: #ffffff !important; }
        .pos-tab-active-encaisser { background-color: #059669 !important; color: #ffffff !important; }
    </style>
    <div x-data="cashRegister({{ $companyId ?? 'null' }}, {{ json_encode($canSell) }}, {{ json_encode($canCollect) }}, {{ json_encode($canCreateCustomer) }}, {{ (int) auth()->id() }})" x-init="init()" class="min-h-screen">
        {{-- Coupure de connexion --}}
        <div x-show="offline" x-cloak role="alert" class="mb-4 rounded-xl px-4 py-3 text-sm font-semibold" style="position:sticky; top:4.5rem; z-index:35; background:#fef3c7; color:#92400e; border:1px solid #fcd34d;">
            Pas de connexion Internet : attendez son retour avant de valider une vente.
        </div>

        {{-- Session fermée - Ouverture de caisse --}}
        <template x-if="!sessionOpen">
            <div class="flex items-center justify-center min-h-[70vh]">
                <div class="relative">
                    {{-- Cercles décoratifs --}}
                    <div class="absolute -top-20 -left-20 w-40 h-40 rounded-full blur-3xl" style="background: linear-gradient(to bottom right, rgba(139, 92, 246, 0.2), rgba(168, 85, 247, 0.2));"></div>
                    <div class="absolute -bottom-20 -right-20 w-40 h-40 rounded-full blur-3xl" style="background: linear-gradient(to bottom right, rgba(217, 70, 239, 0.2), rgba(236, 72, 153, 0.2));"></div>
                    
                    <div class="relative rounded-3xl shadow-2xl p-10 max-w-md border" style="background-color: white; border-color: #f3f4f6;">
                        <div class="text-center">
                            {{-- Icône animée --}}
                            <div class="mx-auto w-24 h-24 rounded-2xl flex items-center justify-center mb-6 animate-pulse" style="background: linear-gradient(to bottom right, #8b5cf6, #9333ea); box-shadow: 0 10px 15px -3px rgba(139, 92, 246, 0.3);">
                                <svg class="w-12 h-12 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/>
                                </svg>
                            </div>
                            
                            <h2 class="text-2xl font-bold mb-2" style="color: #111827;">Ouvrir la Caisse</h2>
                            <p class="mb-8" style="color: #6b7280;">Entrez le montant de départ pour commencer la journée</p>
                            
                            <div class="relative mb-6">
                                <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                                    <span class="text-xl font-semibold" style="color: #9ca3af;">FCFA</span>
                                </div>
                                <input type="number"
                                       x-model="openingAmount"
                                       step="1"
                                       class="w-full pl-10 pr-4 py-4 text-2xl font-bold text-center rounded-2xl transition-all"
                                       style="background-color: #f9fafb; border: 2px solid #e5e7eb; color: #111827;"
                                       placeholder="0">
                            </div>
                            
                            <button @click="openSession()" 
                                    class="w-full py-4 px-6 font-bold text-lg rounded-2xl transition-all duration-300 transform hover:scale-[1.02]"
                                    style="background: linear-gradient(to right, #7c3aed, #9333ea); color: white; box-shadow: 0 10px 15px -3px rgba(139, 92, 246, 0.3);">
                                <span class="flex items-center justify-center gap-3">
                                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
                                    </svg>
                                    Démarrer la Session
                                </span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </template>

        {{-- Session ouverte - Interface POS --}}
        <template x-if="sessionOpen">
            <div class="space-y-6">
                {{-- Header avec stats --}}
                <div class="bg-gradient-to-r from-violet-600 via-purple-600 to-fuchsia-600 rounded-3xl p-6 shadow-xl shadow-purple-500/20" style="background: linear-gradient(to right, #7c3aed, #9333ea, #c026d3);">
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <div class="flex items-center gap-4">
                            <div class="w-14 h-14 rounded-2xl flex items-center justify-center" style="background: rgba(255,255,255,0.2);">
                                <svg class="w-8 h-8 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"/>
                                </svg>
                            </div>
                            <div>
                                <h1 class="text-2xl font-bold text-white">Caisse Enregistreuse</h1>
                                <div class="flex items-center gap-2" style="color: rgba(255,255,255,0.8);">
                                    <span class="w-2 h-2 bg-green-400 rounded-full animate-pulse"></span>
                                    Session active
                                </div>
                            </div>
                        </div>
                        
                        <div class="flex items-center gap-6">
                            {{-- Stats rapides --}}
                            <div class="hidden md:flex items-center gap-6">
                                <div x-show="!sessionStats.amounts_hidden" class="text-center px-4 py-2 rounded-xl" style="background: rgba(255,255,255,0.1);">
                                    <div class="text-2xl font-bold text-white" x-text="formatPrice(sessionStats.total_sales)">0 FCFA</div>
                                    <div class="text-xs" style="color: rgba(255,255,255,0.7);">Ventes</div>
                                </div>
                                <div class="text-center px-4 py-2 rounded-xl" style="background: rgba(255,255,255,0.1);">
                                    <div class="text-2xl font-bold text-white" x-text="sessionStats.sales_count">0</div>
                                    <div class="text-xs" style="color: rgba(255,255,255,0.7);">Tickets</div>
                                </div>
                                <div x-show="!sessionStats.amounts_hidden" class="text-center px-4 py-2 rounded-xl" style="background: rgba(255,255,255,0.1);">
                                    <div class="text-2xl font-bold text-white" x-text="formatPrice(sessionStats.cash_in_drawer)">0 FCFA</div>
                                    <div class="text-xs" style="color: rgba(255,255,255,0.7);">En caisse</div>
                                </div>
                            </div>

                            {{-- Bouton plein écran --}}
                            <button @click="toggleFullscreen()" 
                                    class="p-3 rounded-xl transition-all text-white" style="background: rgba(255,255,255,0.2);"
                                    :title="isFullscreen ? 'Quitter plein écran' : 'Mode plein écran'">
                                <svg x-show="!isFullscreen" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4"/>
                                </svg>
                                <svg x-show="isFullscreen" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 9V4.5M9 9H4.5M9 9L3.75 3.75M9 15v4.5M9 15H4.5M9 15l-5.25 5.25M15 9h4.5M15 9V4.5M15 9l5.25-5.25M15 15h4.5M15 15v4.5m0-4.5l5.25 5.25"/>
                                </svg>
                            </button>

                            {{-- Bouton son --}}
                            <button @click="toggleSound()" 
                                    class="p-3 rounded-xl transition-all text-white" style="background: rgba(255,255,255,0.2);"
                                    :title="soundEnabled ? 'Désactiver les sons' : 'Activer les sons'">
                                <svg x-show="soundEnabled" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.536 8.464a5 5 0 010 7.072m2.828-9.9a9 9 0 010 12.728M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z"/>
                                </svg>
                                <svg x-show="!soundEnabled" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z"/>
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2"/>
                                </svg>
                            </button>

                            {{-- Bouton Rapport --}}
                            <button x-show="!sessionStats.amounts_hidden" @click="openReportModal()" 
                                    class="p-3 rounded-xl transition-all text-white" style="background: rgba(255,255,255,0.2);"
                                    title="Rapport de caisse">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                                </svg>
                            </button>
                            
                            <button @click="showCloseModal = true; closeResult = null" 
                                    class="px-6 py-3 rounded-xl font-semibold transition-all flex items-center gap-2 text-white" style="background: rgba(255,255,255,0.2);">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                </svg>
                                Fermer
                            </button>
                        </div>
                    </div>
                </div>

                {{-- Grille principale --}}
                <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
                    {{-- Colonne gauche - Tabs + contenu --}}
                    <div class="xl:col-span-2 space-y-6">
                        {{-- Onglets (affichés seulement si l'utilisateur a au moins une permission) --}}
                        <template x-if="canSell && canCollect">
                            <div class="flex gap-2">
                                <button @click="activeTab = 'vente'"
                                        class="flex-1 py-3 px-4 rounded-xl font-bold text-sm transition-all flex items-center justify-center gap-2"
                                        :class="activeTab === 'vente' ? 'pos-tab-active-vente shadow-lg' : 'bg-white dark:bg-gray-800 text-gray-600 dark:text-gray-300 border border-gray-200 dark:border-gray-700 hover:border-violet-300'">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                                    Nouvelle vente
                                </button>
                                <button @click="activeTab = 'encaisser'; searchInvoices()"
                                        class="flex-1 py-3 px-4 rounded-xl font-bold text-sm transition-all flex items-center justify-center gap-2"
                                        :class="activeTab === 'encaisser' ? 'pos-tab-active-encaisser shadow-lg' : 'bg-white dark:bg-gray-800 text-gray-600 dark:text-gray-300 border border-gray-200 dark:border-gray-700 hover:border-emerald-300'">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                                    Encaisser une facture
                                </button>
                            </div>
                        </template>

                        {{-- ═══ TAB: Nouvelle vente ═══ --}}
                        <template x-if="activeTab === 'vente' && canSell">
                        <div class="space-y-6">
                        {{-- Barre de recherche --}}
                        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-lg p-4 border border-gray-100 dark:border-gray-700">
                            <div class="flex gap-3">
                                <div class="flex-1 relative">
                                    <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                                        <svg class="w-5 h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                                        </svg>
                                    </div>
                                    <input type="text" 
                                           x-model="searchQuery" 
                                           x-ref="search"
                                           @input="scanMessage = ''"
                                           @input.debounce.300ms="searchProducts()"
                                           @keydown.enter="handleBarcodeEnter()"
                                           class="w-full pl-12 pr-4 py-3 bg-gray-50 dark:bg-gray-700 border-0 rounded-xl focus:ring-2 focus:ring-violet-500 text-lg text-gray-900 dark:text-white placeholder-gray-400 dark:placeholder-gray-500"
                                           placeholder="Rechercher un produit ou scanner un code-barres...">
                                </div>
                                <button @click="toggleScanner()" 
                                        class="px-5 py-3 rounded-xl transition-all flex items-center gap-2 font-medium"
                                        :style="scannerActive ? 'background: #ef4444; color: white;' : 'background: #8b5cf6; color: white;'">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z"/>
                                    </svg>
                                    <span x-text="scannerActive ? 'Stop' : 'Scanner'"></span>
                                </button>
                            </div>
                            <p x-show="scanMessage" x-cloak x-text="scanMessage" role="alert"
                               style="margin-top: 8px; padding: 8px 12px; border-radius: 10px; background: #fef2f2; color: #b91c1c; font-size: 14px; font-weight: 600;"></p>
                            
                            {{-- Scanner vidéo avec html5-qrcode --}}
                            <div x-show="scannerActive" x-transition class="mt-4">
                                <div class="relative rounded-xl overflow-hidden bg-gray-900 max-w-md mx-auto">
                                    <div id="scanner-video" class="w-full" style="min-height: 250px;"></div>
                                    <div class="absolute bottom-2 left-2 right-2 text-center">
                                        <span class="px-3 py-1 bg-black/70 text-white text-xs rounded-full">
                                            Placez le code-barres devant la caméra
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Grille de produits --}}
                        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-lg p-4 border border-gray-100 dark:border-gray-700">
                            <div class="flex items-center justify-between mb-4">
                                <h3 class="font-bold text-gray-900 dark:text-white flex items-center gap-2">
                                    <svg class="w-5 h-5 text-violet-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
                                    </svg>
                                    Produits
                                </h3>
                                <span class="text-sm text-gray-500 dark:text-gray-400" x-text="products.length + ' produit(s)'"></span>
                            </div>
                            
                            <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-3 max-h-[50vh] overflow-y-auto pr-2">
                                <template x-for="product in products" :key="product.id">
                                    <button @click="addToCart(product)" 
                                            class="group relative bg-gradient-to-br from-gray-50 to-gray-100 dark:from-gray-700 dark:to-gray-600 rounded-xl p-4 text-left hover:shadow-lg hover:scale-[1.02] transition-all duration-200 border border-gray-200 dark:border-gray-600 hover:border-violet-300 dark:hover:border-violet-500">
                                        <div class="absolute top-2 right-2 opacity-0 group-hover:opacity-100 transition-opacity">
                                            <span class="w-8 h-8 bg-violet-500 text-white rounded-full flex items-center justify-center shadow-lg">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                                                </svg>
                                            </span>
                                        </div>
                                        <div class="w-12 h-12 bg-gradient-to-br from-violet-500 to-purple-600 rounded-lg flex items-center justify-center mb-3 shadow-md">
                                            <span class="text-white font-bold text-lg" x-text="product.name.charAt(0).toUpperCase()"></span>
                                        </div>
                                        <h4 class="font-semibold text-gray-900 dark:text-white text-sm truncate" x-text="product.name"></h4>
                                        <div class="flex items-center justify-between mt-2">
                                            <span class="text-violet-600 dark:text-violet-400 font-bold" x-text="formatPrice(product.selling_price + product.tax_specific)"></span>
                                            <span class="text-xs px-2 py-1 rounded-full" 
                                                  :class="product.quantity > 10 ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : product.quantity > 0 ? 'bg-yellow-100 text-yellow-700 dark:bg-yellow-900/30 dark:text-yellow-400' : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400'"
                                                  x-text="product.quantity + ' en stock'"></span>
                                        </div>
                                    </button>
                                </template>
                                
                                <template x-if="products.length === 0">
                                    <div class="col-span-full py-12 text-center">
                                        <svg class="w-16 h-16 mx-auto mb-4 text-gray-300 dark:text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
                                        </svg>
                                        <p class="text-gray-500 dark:text-gray-400">Aucun produit trouvé</p>
                                        <p class="text-sm text-gray-400 dark:text-gray-500">Tapez pour rechercher ou scannez un code-barres</p>
                                    </div>
                                </template>
                            </div>
                        </div>
                        </div>
                        </template>

                        {{-- ═══ TAB: Encaisser une facture ═══ --}}
                        <template x-if="activeTab === 'encaisser' && canCollect">
                        <div class="space-y-6">
                            {{-- Recherche facture --}}
                            <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-lg p-4 border border-gray-100 dark:border-gray-700">
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                                        <svg class="w-5 h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                                        </svg>
                                    </div>
                                    <input type="text"
                                           x-model="invoiceSearch"
                                           @input.debounce.400ms="searchInvoices()"
                                           class="w-full pl-12 pr-4 py-3 bg-gray-50 dark:bg-gray-700 border-0 rounded-xl focus:ring-2 focus:ring-emerald-500 text-lg text-gray-900 dark:text-white placeholder-gray-400"
                                           placeholder="N° facture, nom ou téléphone du client...">
                                </div>
                            </div>

                            {{-- Formulaire de paiement pour une facture sélectionnée --}}
                            <template x-if="selectedInvoice">
                                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-lg border border-emerald-200 dark:border-emerald-800 overflow-hidden"
                                     x-transition>
                                    <div class="p-4 bg-emerald-600 text-white">
                                        <div class="flex items-center justify-between">
                                            <div>
                                                <h3 class="font-bold text-lg" x-text="'Facture ' + selectedInvoice.invoice_number"></h3>
                                                <p class="text-emerald-100 text-sm" x-text="selectedInvoice.customer_name + ' — ' + selectedInvoice.date"></p>
                                            </div>
                                            <button @click="cancelInvoiceSelection()" class="p-2 rounded-lg hover:bg-emerald-700 transition-colors">
                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="p-5 space-y-4">
                                        {{-- Résumé montants --}}
                                        <div class="grid grid-cols-3 gap-3">
                                            <div class="bg-gray-50 dark:bg-gray-700 rounded-xl p-3 text-center">
                                                <p class="text-xs text-gray-500 dark:text-gray-400 uppercase font-bold">Total facture</p>
                                                <p class="text-lg font-black text-gray-900 dark:text-white" x-text="formatPrice(selectedInvoice.total)"></p>
                                            </div>
                                            <div class="bg-green-50 dark:bg-green-900/20 rounded-xl p-3 text-center">
                                                <p class="text-xs text-green-600 dark:text-green-400 uppercase font-bold">Déjà payé</p>
                                                <p class="text-lg font-black text-green-600 dark:text-green-400" x-text="formatPrice(selectedInvoice.amount_paid)"></p>
                                            </div>
                                            <div class="bg-red-50 dark:bg-red-900/20 rounded-xl p-3 text-center">
                                                <p class="text-xs text-red-600 dark:text-red-400 uppercase font-bold">Reste à payer</p>
                                                <p class="text-lg font-black text-red-600 dark:text-red-400" x-text="formatPrice(selectedInvoice.remaining)"></p>
                                            </div>
                                        </div>

                                        {{-- Mode de paiement --}}
                                        <div>
                                            <label class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400 mb-2 block">Mode de paiement</label>
                                            <div class="grid grid-cols-4 gap-2">
                                                <template x-for="method in [{id:'cash', label:'Espèces', color:'#10b981'}, {id:'card', label:'Carte', color:'#3b82f6'}, {id:'mobile', label:'Mobile', color:'#f97316'}, {id:'transfer', label:'Virement', color:'#8b5cf6'}]" :key="method.id">
                                                    <button @click="invoicePaymentMethod = method.id"
                                                            class="py-2.5 px-2 rounded-xl border-2 transition-all text-xs font-bold text-center"
                                                            :style="invoicePaymentMethod === method.id ? `background: ${method.color}; color: white; border-color: ${method.color};` : ''"
                                                            :class="invoicePaymentMethod !== method.id ? 'bg-white dark:bg-gray-700 text-gray-600 dark:text-gray-300 border-gray-200 dark:border-gray-600' : ''"
                                                            x-text="method.label">
                                                    </button>
                                                </template>
                                            </div>

                                            {{-- Paiement par l'épargne / tontine du client (si solde disponible) --}}
                                            <template x-if="(selectedInvoice.savings_balance || 0) > 0">
                                                <button type="button"
                                                        @click="invoicePaymentMethod = 'savings'; invoiceAmount = Math.min(parseFloat(invoiceAmount) || selectedInvoice.remaining, selectedInvoice.remaining, selectedInvoice.savings_balance)"
                                                        class="mt-2 w-full py-2.5 px-3 rounded-xl border-2 transition-all text-xs font-bold flex items-center justify-between gap-2"
                                                        :style="invoicePaymentMethod === 'savings' ? 'background:#6366f1; color:white; border-color:#6366f1;' : ''"
                                                        :class="invoicePaymentMethod !== 'savings' ? 'bg-white dark:bg-gray-700 text-indigo-700 dark:text-indigo-300 border-indigo-200 dark:border-indigo-700' : ''">
                                                    <span class="flex items-center gap-1.5">
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
                                                        Épargne du client
                                                    </span>
                                                    <span x-text="'Solde : ' + formatPrice(selectedInvoice.savings_balance)"></span>
                                                </button>
                                            </template>
                                            <template x-if="invoicePaymentMethod === 'savings'">
                                                <p class="mt-2 text-xs text-indigo-600 dark:text-indigo-400">
                                                    Le montant est débité du solde d'épargne (max <span x-text="formatPrice(Math.min(selectedInvoice.remaining, selectedInvoice.savings_balance))"></span>).
                                                </p>
                                            </template>
                                        </div>

                                        {{-- Montant à encaisser --}}
                                        <div>
                                            <label class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400 mb-2 block">Montant à encaisser</label>
                                            <div class="relative">
                                                <input type="number"
                                                       x-model="invoiceAmount"
                                                       style="padding-right: 4.75rem;"
                                                       class="w-full bg-gray-50 dark:bg-gray-700 text-gray-900 dark:text-white border border-gray-300 dark:border-gray-600 rounded-xl py-3 pl-4 text-right text-xl font-bold focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500"
                                                       :max="invoicePaymentMethod === 'savings' ? Math.min(selectedInvoice.remaining, selectedInvoice.savings_balance) : selectedInvoice.remaining"
                                                       min="1" step="1">
                                                <span class="absolute right-4 top-1/2 -translate-y-1/2 text-gray-400 font-bold text-sm pointer-events-none">FCFA</span>
                                            </div>
                                            <div class="flex gap-2 mt-2">
                                                <button @click="invoiceAmount = invoicePaymentMethod === 'savings' ? Math.min(selectedInvoice.remaining, selectedInvoice.savings_balance) : selectedInvoice.remaining"
                                                        class="flex-1 py-2 text-xs font-bold rounded-lg bg-emerald-100 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-400 hover:bg-emerald-200 transition-colors">
                                                    Totalité
                                                </button>
                                                <button @click="invoiceAmount = Math.round(selectedInvoice.remaining / 2)"
                                                        class="flex-1 py-2 text-xs font-bold rounded-lg bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300 hover:bg-gray-200 transition-colors">
                                                    50%
                                                </button>
                                                <button @click="invoiceAmount = Math.round(selectedInvoice.remaining / 4)"
                                                        class="flex-1 py-2 text-xs font-bold rounded-lg bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300 hover:bg-gray-200 transition-colors">
                                                    25%
                                                </button>
                                            </div>
                                        </div>

                                        {{-- Bouton valider --}}
                                        <button @click="submitInvoicePayment()"
                                                :disabled="invoiceProcessing || !invoiceAmount || parseFloat(invoiceAmount) <= 0 || parseFloat(invoiceAmount) > selectedInvoice.remaining || (invoicePaymentMethod === 'savings' && parseFloat(invoiceAmount) > selectedInvoice.savings_balance)"
                                                class="w-full py-4 rounded-xl font-bold text-sm uppercase tracking-wider transition-all disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-3"
                                                style="background: linear-gradient(to right, #10b981, #14b8a6); color: white; box-shadow: 0 10px 15px -3px rgba(16, 185, 129, 0.3);">
                                            <template x-if="!invoiceProcessing">
                                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                            </template>
                                            <template x-if="invoiceProcessing">
                                                <svg class="w-6 h-6 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
                                            </template>
                                            <span x-text="invoiceProcessing ? 'Traitement...' : 'Encaisser ' + formatPrice(parseFloat(invoiceAmount) || 0)"></span>
                                        </button>
                                    </div>
                                </div>
                            </template>

                            {{-- La liste des factures est affichée dans la colonne de droite (panneau Factures impayées) --}}
                            <template x-if="!selectedInvoice">
                                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-lg border border-gray-100 dark:border-gray-700 p-8 text-center">
                                    <svg class="w-14 h-14 mx-auto mb-4 text-gray-300 dark:text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                                    <p class="text-gray-500 dark:text-gray-400 font-medium">Sélectionnez une facture à droite</p>
                                    <p class="text-sm text-gray-400 dark:text-gray-500 mt-1">ou recherchez-la ci-dessus pour l'encaisser</p>
                                </div>
                            </template>
                        </div>
                        </template>
                    </div>

                    {{-- Colonne droite - Panier (vente) / Factures impayées (encaisser) --}}
                    <div class="space-y-0">
                        {{-- Panier (mode vente uniquement) --}}
                        <div x-show="activeTab === 'vente'" class="bg-white dark:bg-gray-800 rounded-3xl shadow-2xl border border-gray-200/50 dark:border-gray-700/50 flex flex-col overflow-hidden">
                            {{-- Header panier avec dégradé --}}
                            <div class="relative p-4" style="background: linear-gradient(to right, #1e293b, #334155, #1e293b);">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-3">
                                        <div class="w-10 h-10 rounded-xl flex items-center justify-center" style="background: linear-gradient(to bottom right, #34d399, #14b8a6); box-shadow: 0 4px 14px rgba(52, 211, 153, 0.4);">
                                            <svg class="w-5 h-5" style="color: white;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"/>
                                            </svg>
                                        </div>
                                        <div>
                                            <h3 class="font-bold text-base" style="color: white;">Panier</h3>
                                            <p class="text-xs" style="color: #94a3b8;">Ticket en cours</p>
                                        </div>
                                    </div>
                                    <div class="flex items-center">
                                        <span class="px-3 py-1.5 rounded-lg text-sm font-bold" style="background: rgba(255,255,255,0.15); color: white; border: 1px solid rgba(255,255,255,0.2);" x-text="cart.length + ' article(s)'"></span>
                                    </div>
                                </div>
                            </div>
                            
                            {{-- Sélecteur de client (optionnel — pour épargne / fidélité) --}}
                            <div class="px-4 pt-3 bg-white dark:bg-gray-800 border-b border-gray-100 dark:border-gray-700 relative" style="z-index:30;">
                                <template x-if="!selectedCustomer">
                                    <div class="relative pb-3">
                                        <input type="text" x-ref="customerInput" x-model="customerSearch" @input.debounce.350ms="searchCustomers()"
                                               placeholder="Client (optionnel) — nom ou téléphone…"
                                               class="w-full rounded-xl border border-gray-200 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-white focus:ring-2 focus:ring-emerald-500">
                                        <template x-if="customerResults.length">
                                            <div class="absolute left-0 right-0 mt-1 max-h-48 overflow-y-auto rounded-xl border border-gray-200 dark:border-gray-600 bg-white dark:bg-gray-800 shadow-xl" style="z-index:40;">
                                                <template x-for="c in customerResults" :key="c.id">
                                                    <button type="button" @click="selectCustomer(c)" class="flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-emerald-50 dark:hover:bg-emerald-900/20 border-b border-gray-50 dark:border-gray-700">
                                                        <span><span class="font-semibold text-gray-800 dark:text-gray-100" x-text="c.name"></span> <span class="text-xs text-gray-400" x-text="c.phone"></span></span>
                                                        <span class="text-xs font-bold text-emerald-600" x-show="c.savings_balance > 0" x-text="'Épargne : ' + formatPrice(c.savings_balance)"></span>
                                                    </button>
                                                </template>
                                            </div>
                                        </template>
                                        <template x-if="canCreateCustomer && !showNewCustomer">
                                            <button type="button" @click="openNewCustomer()" class="mt-2 text-xs font-bold text-emerald-600">+ Nouveau client</button>
                                        </template>
                                        <template x-if="showNewCustomer">
                                            <div class="mt-2 space-y-2 rounded-xl border border-emerald-200 dark:border-emerald-800 bg-emerald-50 dark:bg-emerald-900/20 p-3">
                                                <input type="text" x-model="newCustomerName" maxlength="255" placeholder="Nom du client" aria-label="Nom du client"
                                                       class="w-full rounded-lg border border-gray-200 dark:border-gray-600 bg-white dark:bg-gray-800 px-3 py-2 text-sm text-gray-900 dark:text-white">
                                                <input type="tel" x-model="newCustomerPhone" maxlength="50" placeholder="Téléphone (conseillé)" aria-label="Téléphone du client"
                                                       class="w-full rounded-lg border border-gray-200 dark:border-gray-600 bg-white dark:bg-gray-800 px-3 py-2 text-sm text-gray-900 dark:text-white">
                                                <p x-show="newCustomerError" x-text="newCustomerError" class="text-xs font-semibold" style="color:#dc2626;"></p>
                                                <div class="flex items-center justify-between">
                                                    <button type="button" @click="showNewCustomer = false" class="text-xs font-semibold text-gray-500">Annuler</button>
                                                    <button type="button" @click="createCustomer()" :disabled="creatingCustomer || !newCustomerName.trim()"
                                                            class="rounded-lg px-3 py-2 text-xs font-bold disabled:opacity-50" style="background:#059669; color:#fff;">Ajouter ce client</button>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="selectedCustomer">
                                    <div class="mb-3 flex items-center justify-between rounded-xl bg-emerald-50 dark:bg-emerald-900/20 px-3 py-2">
                                        <div class="text-sm">
                                            <span class="font-bold text-emerald-800 dark:text-emerald-300" x-text="selectedCustomer.name"></span>
                                            <span class="ml-2 text-xs font-semibold text-emerald-600" x-show="selectedCustomer.savings_balance > 0" x-text="'Épargne : ' + formatPrice(selectedCustomer.savings_balance)"></span>
                                        </div>
                                        <button type="button" @click="clearCustomer()" class="text-xs font-semibold text-gray-500 hover:text-red-500">Retirer</button>
                                    </div>
                                </template>
                            </div>

                            {{-- Liste des articles avec scroll custom --}}
                            <div class="overflow-y-auto p-4 space-y-2 bg-gradient-to-b from-gray-50 to-white dark:from-gray-800 dark:to-gray-900 custom-scrollbar" style="overscroll-behavior: contain; min-height: 120px; max-height: 40vh;">
                                <template x-for="(item, index) in cart" :key="index">
                                    <div class="group bg-white dark:bg-gray-800 rounded-2xl p-4 shadow-sm hover:shadow-md transition-all duration-300 border border-gray-100 dark:border-gray-700 hover:border-violet-200 dark:hover:border-violet-800">
                                        <div class="flex items-center gap-4">
                                            {{-- Avatar produit --}}
                                            <div class="w-14 h-14 bg-gradient-to-br from-violet-500 to-purple-600 rounded-xl flex items-center justify-center shadow-md flex-shrink-0">
                                                <span class="text-white font-bold text-lg" x-text="item.name.charAt(0).toUpperCase()"></span>
                                            </div>
                                            {{-- Infos produit --}}
                                            <div class="flex-1 min-w-0">
                                                <h4 class="font-semibold text-gray-900 dark:text-white truncate text-sm" x-text="item.name"></h4>
                                                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5" x-text="formatPrice(item.price + item.tax) + ' / unité'"></p>
                                            </div>
                                            {{-- Prix total --}}
                                            <div class="text-right flex-shrink-0">
                                                <p class="font-black text-lg text-violet-600 dark:text-violet-400" x-text="formatPrice((item.price + item.tax) * item.quantity)"></p>
                                            </div>
                                        </div>
                                        {{-- Contrôles quantité --}}
                                        <div class="flex items-center justify-between mt-3 pt-3 border-t border-gray-100 dark:border-gray-700">
                                            <div class="flex items-center gap-2 bg-gray-100 dark:bg-gray-700 rounded-xl p-1">
                                                <button @click="decrementItem(index)" class="w-9 h-9 bg-white dark:bg-gray-600 rounded-lg flex items-center justify-center hover:bg-red-50 dark:hover:bg-red-900/30 hover:text-red-500 transition-all shadow-sm text-gray-600 dark:text-gray-300">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M20 12H4"/>
                                                    </svg>
                                                </button>
                                                <span class="w-12 text-center font-bold text-gray-900 dark:text-white text-lg" x-text="item.quantity"></span>
                                                <button @click="incrementItem(index)" class="w-9 h-9 bg-white dark:bg-gray-600 rounded-lg flex items-center justify-center hover:bg-green-50 dark:hover:bg-green-900/30 hover:text-green-500 transition-all shadow-sm text-gray-600 dark:text-gray-300">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/>
                                                    </svg>
                                                </button>
                                            </div>
                                            <button @click="removeItem(index)" class="w-9 h-9 text-gray-400 hover:text-red-500 hover:bg-red-50 dark:hover:bg-red-900/20 rounded-lg transition-all flex items-center justify-center">
                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                                                </svg>
                                            </button>
                                        </div>
                                    </div>
                                </template>
                                
                                {{-- Panier vide --}}
                                <template x-if="cart.length === 0">
                                    <div class="flex flex-col items-center justify-center h-full py-12">
                                        <div class="w-24 h-24 bg-gray-100 dark:bg-gray-700 rounded-full flex items-center justify-center mb-4">
                                            <svg class="w-12 h-12 text-gray-300 dark:text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"/>
                                            </svg>
                                        </div>
                                        <p class="font-semibold text-gray-500 dark:text-gray-400 text-lg">Panier vide</p>
                                        <p class="text-sm text-gray-400 dark:text-gray-500 mt-1">Scannez ou cliquez sur un produit</p>
                                    </div>
                                </template>
                            </div>
                            
                            {{-- Section Paiement --}}
                            <div class="border-t-2 border-gray-200 dark:border-gray-700 flex-shrink-0">
                                {{-- Modes de paiement --}}
                                <div class="px-4 pt-3 pb-2 bg-gray-50 dark:bg-gray-800/50">
                                    <div class="grid grid-cols-4 gap-2 mb-2">
                                        {{-- Cash --}}
                                        <button type="button" @click="paymentMethod = 'cash'; receivedAmount = ''; playAddToCart()"
                                                class="py-2.5 px-2 rounded-xl border-2 transition-all duration-200 flex items-center justify-center gap-2"
                                                :style="paymentMethod === 'cash' ? 'background: #10b981; color: white; border-color: #10b981; box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);' : ''"
                                                :class="paymentMethod !== 'cash' ? 'bg-white dark:bg-gray-700 text-gray-600 dark:text-gray-300 hover:bg-emerald-50 dark:hover:bg-emerald-900/20 border-gray-200 dark:border-gray-600 hover:border-emerald-300' : ''">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                                            <span class="text-xs font-bold">Espèces</span>
                                        </button>
                                        {{-- Carte --}}
                                        <button type="button" @click="paymentMethod = 'card'; receivedAmount = ''; playAddToCart()"
                                                class="py-2.5 px-2 rounded-xl border-2 transition-all duration-200 flex items-center justify-center gap-2"
                                                :style="paymentMethod === 'card' ? 'background: #3b82f6; color: white; border-color: #3b82f6; box-shadow: 0 4px 12px rgba(59, 130, 246, 0.3);' : ''"
                                                :class="paymentMethod !== 'card' ? 'bg-white dark:bg-gray-700 text-gray-600 dark:text-gray-300 hover:bg-blue-50 dark:hover:bg-blue-900/20 border-gray-200 dark:border-gray-600 hover:border-blue-300' : ''">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
                                            <span class="text-xs font-bold">Carte</span>
                                        </button>
                                        {{-- Mobile --}}
                                        <button type="button" @click="paymentMethod = 'mobile'; receivedAmount = ''; playAddToCart()"
                                                class="py-2.5 px-2 rounded-xl border-2 transition-all duration-200 flex items-center justify-center gap-2"
                                                :style="paymentMethod === 'mobile' ? 'background: #f97316; color: white; border-color: #f97316; box-shadow: 0 4px 12px rgba(249, 115, 22, 0.3);' : ''"
                                                :class="paymentMethod !== 'mobile' ? 'bg-white dark:bg-gray-700 text-gray-600 dark:text-gray-300 hover:bg-orange-50 dark:hover:bg-orange-900/20 border-gray-200 dark:border-gray-600 hover:border-orange-300' : ''">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                                            <span class="text-xs font-bold">Mobile</span>
                                        </button>
                                        {{-- Mixte --}}
                                        <button type="button" @click="paymentMethod = 'mixed'; receivedAmount = ''; playAddToCart()"
                                                class="py-2.5 px-2 rounded-xl border-2 transition-all duration-200 flex items-center justify-center gap-2"
                                                :style="paymentMethod === 'mixed' ? 'background: #8b5cf6; color: white; border-color: #8b5cf6; box-shadow: 0 4px 12px rgba(139, 92, 246, 0.3);' : ''"
                                                :class="paymentMethod !== 'mixed' ? 'bg-white dark:bg-gray-700 text-gray-600 dark:text-gray-300 hover:bg-violet-50 dark:hover:bg-violet-900/20 border-gray-200 dark:border-gray-600 hover:border-violet-300' : ''">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"/></svg>
                                            <span class="text-xs font-bold">Mixte</span>
                                        </button>
                                    </div>

                                    {{-- Toggle paiement partiel --}}
                                    <template x-if="cart.length > 0">
                                        <label class="mt-2 flex items-center justify-between py-2.5 px-3 rounded-xl border-2 cursor-pointer select-none transition-all"
                                               :class="isPartialPayment ? 'bg-amber-50 dark:bg-amber-900/20 border-amber-400 dark:border-amber-600' : 'bg-white dark:bg-gray-700 border-gray-200 dark:border-gray-600 hover:border-gray-300'">
                                            <div class="flex items-center gap-2.5">
                                                <svg class="w-5 h-5 flex-shrink-0" :class="isPartialPayment ? 'text-amber-500' : 'text-gray-400'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                                <span class="text-sm font-semibold" :class="isPartialPayment ? 'text-amber-700 dark:text-amber-300' : 'text-gray-600 dark:text-gray-300'">Paiement partiel</span>
                                            </div>
                                            <button type="button"
                                                    @click="isPartialPayment = !isPartialPayment; if (!isPartialPayment) amountPaid = ''; if (isPartialPayment) isCreditSale = false"
                                                    class="relative w-12 h-7 rounded-full transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500 flex-shrink-0"
                                                    :class="isPartialPayment ? 'bg-green-500' : 'bg-gray-300 dark:bg-gray-500'"
                                                    role="switch"
                                                    :aria-checked="isPartialPayment">
                                                <span class="absolute top-[3px] left-[3px] w-[22px] h-[22px] rounded-full bg-white shadow-md transition-transform duration-200"
                                                      :class="isPartialPayment ? 'translate-x-5' : 'translate-x-0'"></span>
                                            </button>
                                        </label>
                                    </template>

                                    {{-- Toggle « À crédit » : vente non payée, montant total dû --}}
                                    <template x-if="cart.length > 0">
                                        <label class="mt-2 flex items-center justify-between py-2.5 px-3 rounded-xl border-2 cursor-pointer select-none transition-all"
                                               :class="isCreditSale ? 'bg-rose-50 dark:bg-rose-900/20 border-rose-400 dark:border-rose-600' : 'bg-white dark:bg-gray-700 border-gray-200 dark:border-gray-600 hover:border-gray-300'">
                                            <div class="flex items-center gap-2.5">
                                                <svg class="w-5 h-5 flex-shrink-0" :class="isCreditSale ? 'text-rose-500' : 'text-gray-400'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
                                                <span class="text-sm font-semibold" :class="isCreditSale ? 'text-rose-700 dark:text-rose-300' : 'text-gray-600 dark:text-gray-300'">À crédit (payer plus tard)</span>
                                            </div>
                                            <button type="button"
                                                    @click="isCreditSale = !isCreditSale; if (isCreditSale) { isPartialPayment = false; amountPaid = ''; }"
                                                    class="relative w-12 h-7 rounded-full transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500 flex-shrink-0"
                                                    :class="isCreditSale ? 'bg-green-500' : 'bg-gray-300 dark:bg-gray-500'"
                                                    role="switch"
                                                    :aria-checked="isCreditSale">
                                                <span class="absolute top-[3px] left-[3px] w-[22px] h-[22px] rounded-full bg-white shadow-md transition-transform duration-200"
                                                      :class="isCreditSale ? 'translate-x-5' : 'translate-x-0'"></span>
                                            </button>
                                        </label>
                                    </template>

                                    {{-- Bandeau info vente à crédit --}}
                                    <template x-if="isCreditSale && cart.length > 0">
                                        <div class="mt-2 p-3 bg-rose-50 dark:bg-rose-900/20 rounded-xl border border-rose-200 dark:border-rose-800 flex items-center justify-between">
                                            <span class="text-sm text-rose-700 dark:text-rose-400 font-semibold">0 F encaissé — montant total dû</span>
                                            <span class="font-black text-base text-rose-600" x-text="formatPrice(amountDue)"></span>
                                        </div>
                                    </template>

                                    {{-- Toggle « À retirer » : marchandise payée mais laissée en magasin --}}
                                    <template x-if="cart.length > 0">
                                        <label class="mt-2 flex items-center justify-between py-2.5 px-3 rounded-xl border-2 cursor-pointer select-none transition-all"
                                               :class="deliveryStatus === 'to_deliver' ? 'bg-teal-50 dark:bg-teal-900/20 border-teal-400 dark:border-teal-600' : 'bg-white dark:bg-gray-700 border-gray-200 dark:border-gray-600 hover:border-gray-300'">
                                            <div class="flex items-center gap-2.5">
                                                <svg class="w-5 h-5 flex-shrink-0" :class="deliveryStatus === 'to_deliver' ? 'text-teal-500' : 'text-gray-400'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
                                                <span class="text-sm font-semibold" :class="deliveryStatus === 'to_deliver' ? 'text-teal-700 dark:text-teal-300' : 'text-gray-600 dark:text-gray-300'">
                                                    <span x-text="deliveryStatus === 'to_deliver' ? 'À retirer (laissé en magasin)' : 'Emporté immédiatement'"></span>
                                                </span>
                                            </div>
                                            <button type="button"
                                                    @click="deliveryStatus = deliveryStatus === 'to_deliver' ? 'delivered' : 'to_deliver'"
                                                    class="relative w-12 h-7 rounded-full transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500 flex-shrink-0"
                                                    :class="deliveryStatus === 'to_deliver' ? 'bg-green-500' : 'bg-gray-300 dark:bg-gray-500'"
                                                    role="switch"
                                                    :aria-checked="deliveryStatus === 'to_deliver'">
                                                <span class="absolute top-[3px] left-[3px] w-[22px] h-[22px] rounded-full bg-white shadow-md transition-transform duration-200"
                                                      :class="deliveryStatus === 'to_deliver' ? 'translate-x-5' : 'translate-x-0'"></span>
                                            </button>
                                        </label>
                                    </template>

                                    {{-- Utiliser l'épargne du client --}}
                                    <template x-if="selectedCustomer && selectedCustomer.savings_balance > 0 && cart.length > 0">
                                        <div class="mt-2 p-3 bg-indigo-50 dark:bg-indigo-900/20 rounded-xl border border-indigo-200 dark:border-indigo-800">
                                            <label class="text-[10px] font-bold uppercase tracking-wider text-indigo-700 dark:text-indigo-400 mb-1 block">
                                                Utiliser l'épargne (solde : <span x-text="formatPrice(selectedCustomer.savings_balance)"></span>)
                                            </label>
                                            <div class="flex items-center gap-2">
                                                <input type="number" x-model="savingsAmount" min="0" step="1"
                                                       :max="Math.min(selectedCustomer.savings_balance, cartTotal)"
                                                       placeholder="0"
                                                       class="w-full bg-white dark:bg-gray-800 text-gray-900 dark:text-white border border-indigo-300 dark:border-indigo-700 rounded-lg py-2 px-3 text-right text-lg font-bold focus:ring-2 focus:ring-indigo-500">
                                                <button type="button" @click="savingsAmount = Math.min(selectedCustomer.savings_balance, cartTotal)"
                                                        class="whitespace-nowrap rounded-lg bg-indigo-500 px-3 py-2 text-xs font-bold text-white hover:bg-indigo-600">Max</button>
                                            </div>
                                            <div class="mt-1.5 flex items-center justify-between rounded-lg bg-indigo-100/50 dark:bg-indigo-900/30 px-3 py-1.5">
                                                <span class="text-sm font-semibold text-indigo-700 dark:text-indigo-400">Reste à payer</span>
                                                <span class="font-black text-base text-indigo-700 dark:text-indigo-300" x-text="formatPrice(Math.max(0, cartTotal - (parseFloat(savingsAmount) || 0)))"></span>
                                            </div>
                                        </div>
                                    </template>

                                    {{-- Montant payé (paiement partiel) --}}
                                    <template x-if="isPartialPayment && cart.length > 0">
                                        <div class="mt-2 p-3 bg-amber-50 dark:bg-amber-900/20 rounded-xl border border-amber-200 dark:border-amber-800"
                                             x-transition:enter="transition ease-out duration-200"
                                             x-transition:enter-start="opacity-0 transform -translate-y-2"
                                             x-transition:enter-end="opacity-100 transform translate-y-0">
                                            <div class="space-y-2">
                                                <div>
                                                    <label class="text-xs font-bold uppercase tracking-wider text-amber-600 dark:text-amber-400 mb-1 block">Montant payé</label>
                                                    <div class="relative">
                                                        <input type="number"
                                                               x-model="amountPaid"
                                                               class="w-full bg-white dark:bg-gray-800 text-gray-900 dark:text-white border border-amber-300 dark:border-amber-700 rounded-lg py-2.5 pl-3 pr-14 text-right text-lg font-bold focus:ring-2 focus:ring-amber-500 focus:border-amber-500 transition-all"
                                                               placeholder="0"
                                                               :max="amountDue"
                                                               min="0"
                                                               step="1">
                                                        <span class="absolute right-3 top-1/2 -translate-y-1/2 text-amber-500 font-bold text-sm">FCFA</span>
                                                    </div>
                                                </div>
                                                <div class="flex items-center justify-between bg-amber-100/50 dark:bg-amber-900/30 rounded-lg px-3 py-1.5">
                                                    <span class="text-sm text-amber-700 dark:text-amber-400 font-semibold">Reste à payer</span>
                                                    <span class="font-black text-base text-red-500" x-text="formatPrice(Math.max(0, amountDue - (parseFloat(amountPaid) || 0)))"></span>
                                                </div>
                                            </div>
                                        </div>
                                    </template>

                                    {{-- Dette sans nom : on ne saurait pas à qui la réclamer --}}
                                    <template x-if="needsCustomer">
                                        <div class="mt-2 p-3 rounded-xl text-sm font-semibold" role="alert" style="background:#fff1f2; color:#be123c; border:1px solid #fda4af;">
                                            Choisissez le client : sans son nom, on ne saura pas qui doit payer le reste.
                                            <button type="button" @click="$refs.customerInput?.focus()" class="mt-1 block font-bold" style="text-decoration:underline;">Chercher le client</button>
                                        </div>
                                    </template>

                                    {{-- Paiement mixte : qui paie quoi --}}
                                    <template x-if="paymentMethod === 'mixed' && cart.length > 0 && !isCreditSale">
                                        <div class="mt-2 p-3 rounded-xl" style="background:rgba(139,92,246,.08); border:1px solid rgba(139,92,246,.35);">
                                            <div class="grid grid-cols-2 gap-3">
                                                <div>
                                                    <label for="pos-mixed-mobile" class="text-xs font-bold mb-1 block text-gray-600 dark:text-gray-300">Par mobile money</label>
                                                    <input id="pos-mixed-mobile" type="number" x-model="mixedMobile" min="0" step="1" placeholder="0" class="w-full bg-white dark:bg-gray-800 text-gray-900 dark:text-white border border-gray-300 dark:border-gray-600 rounded-lg py-2.5 px-3 text-right text-lg font-bold">
                                                </div>
                                                <div>
                                                    <label for="pos-mixed-card" class="text-xs font-bold mb-1 block text-gray-600 dark:text-gray-300">Par carte</label>
                                                    <input id="pos-mixed-card" type="number" x-model="mixedCard" min="0" step="1" placeholder="0" class="w-full bg-white dark:bg-gray-800 text-gray-900 dark:text-white border border-gray-300 dark:border-gray-600 rounded-lg py-2.5 px-3 text-right text-lg font-bold">
                                                </div>
                                            </div>
                                            <div class="mt-2 flex items-center justify-between">
                                                <span class="text-sm font-semibold text-gray-600 dark:text-gray-300">Le reste en espèces</span>
                                                <span class="font-black text-lg" :style="mixedCash < 0 ? 'color:#dc2626' : 'color:#059669'" x-text="formatPrice(Math.max(0, mixedCash))"></span>
                                            </div>
                                            <p x-show="mixedError" x-text="mixedError" class="mt-1 text-xs font-semibold" style="color:#dc2626;"></p>
                                        </div>
                                    </template>

                                    {{-- Montant reçu et Monnaie (part en espèces) --}}
                                    <template x-if="cart.length > 0 && cashDue > 0 && !isPartialPayment && !isCreditSale && (paymentMethod === 'cash' || !mixedError)">
                                        <div class="mt-2 p-3 bg-emerald-50 dark:bg-emerald-900/20 rounded-xl border border-emerald-200 dark:border-emerald-800"
                                             x-transition:enter="transition ease-out duration-200"
                                             x-transition:enter-start="opacity-0 transform -translate-y-2"
                                             x-transition:enter-end="opacity-100 transform translate-y-0">
                                            {{-- Montant reçu + Monnaie côte à côte --}}
                                            <div class="grid grid-cols-2 gap-3 mb-3">
                                                <div>
                                                    <label class="text-[10px] font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-400 mb-1 block">Reçu du client</label>
                                                    <div class="relative">
                                                        <input type="number"
                                                               x-model="receivedAmount"
                                                               class="w-full bg-white dark:bg-gray-800 text-gray-900 dark:text-white border border-emerald-300 dark:border-emerald-700 rounded-lg py-2.5 pl-3 pr-14 text-right text-lg font-bold focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 transition-all"
                                                               placeholder="0"
                                                               step="1">
                                                        <span class="absolute right-3 top-1/2 -translate-y-1/2 text-emerald-500 font-bold text-xs">FCFA</span>
                                                    </div>
                                                </div>
                                                <div>
                                                    <label class="text-[10px] font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-400 mb-1 block">Monnaie à rendre</label>
                                                    <div class="h-[42px] rounded-lg flex items-center justify-end px-3 border transition-all"
                                                         :class="!receivedAmount ? 'bg-gray-50 dark:bg-gray-800 border-gray-200 dark:border-gray-700' : changeAmount >= 0 ? 'bg-green-100 dark:bg-green-900/30 border-green-300 dark:border-green-700' : 'bg-red-100 dark:bg-red-900/30 border-red-300 dark:border-red-700'">
                                                        <span class="font-black text-lg"
                                                              :class="!receivedAmount ? 'text-gray-300 dark:text-gray-600' : changeAmount >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'"
                                                              x-text="receivedAmount ? formatPrice(Math.abs(changeAmount)) : '0 FCFA'">
                                                        </span>
                                                    </div>
                                                </div>
                                            </div>

                                            {{-- Boutons raccourcis montants --}}
                                            <div class="grid grid-cols-6 gap-1.5">
                                                <button type="button"
                                                        @click="receivedAmount = cashDue"
                                                        class="py-1.5 text-[10px] font-bold rounded-md bg-emerald-600 text-white hover:bg-emerald-700 transition-all">
                                                    Exact
                                                </button>
                                                <template x-for="amount in [500, 1000, 2000, 5000, 10000]" :key="amount">
                                                    <button type="button"
                                                            @click="receivedAmount = amount"
                                                            class="py-1.5 text-[10px] font-bold rounded-md bg-white dark:bg-gray-700 text-emerald-700 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-800 hover:bg-emerald-100 dark:hover:bg-emerald-900/40 transition-all"
                                                            x-text="(amount >= 1000 ? (amount/1000) + 'K' : amount)">
                                                    </button>
                                                </template>
                                            </div>
                                            <div class="grid grid-cols-4 gap-1.5 mt-1.5">
                                                <template x-for="amount in [15000, 20000, 25000, 50000]" :key="amount">
                                                    <button type="button"
                                                            @click="receivedAmount = amount"
                                                            class="py-1.5 text-[10px] font-bold rounded-md bg-white dark:bg-gray-700 text-emerald-700 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-800 hover:bg-emerald-100 dark:hover:bg-emerald-900/40 transition-all"
                                                            x-text="(amount/1000) + 'K'">
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>

                                {{-- Remise (montant en FCFA) --}}
                                <div class="px-4 pt-3 pb-1 bg-white dark:bg-gray-800" x-show="cart.length > 0">
                                    <div class="flex items-center justify-between gap-2">
                                        <label class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">Remise</label>
                                        <div class="relative">
                                            <input type="number" x-model="discountValue" min="0" step="1" placeholder="0"
                                                   class="w-32 text-right bg-gray-50 dark:bg-gray-700 border border-gray-200 dark:border-gray-600 rounded-lg py-1.5 pl-3 pr-12 text-sm font-bold text-gray-900 dark:text-white focus:ring-2 focus:ring-violet-500">
                                            <span class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 text-xs font-semibold">FCFA</span>
                                        </div>
                                    </div>
                                    <div x-show="discountAmount > 0" class="mt-2 space-y-1 text-sm">
                                        <div class="flex justify-between text-gray-500 dark:text-gray-400">
                                            <span>Sous-total</span>
                                            <span x-text="formatPrice(cartSubtotal)"></span>
                                        </div>
                                        <div class="flex justify-between font-medium text-red-500">
                                            <span>Remise</span>
                                            <span x-text="'- ' + formatPrice(discountAmount)"></span>
                                        </div>
                                    </div>
                                </div>

                                {{-- Section Total --}}
                                <div class="p-4 bg-gradient-to-r from-slate-900 via-slate-800 to-slate-900 relative overflow-hidden">
                                    <div class="absolute inset-0 bg-[url('data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iNjAiIGhlaWdodD0iNjAiIHZpZXdCb3g9IjAgMCA2MCA2MCIgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIj48ZyBmaWxsPSJub25lIiBmaWxsLXJ1bGU9ImV2ZW5vZGQiPjxnIGZpbGw9IiNmZmYiIGZpbGwtb3BhY2l0eT0iMC4wMyI+PHBhdGggZD0iTTM2IDM0djItSDI0di0yaDEyek0zNiAyNHYySDI0di0yaDEyeiIvPjwvZz48L2c+PC9zdmc+')] opacity-30"></div>
                                    <div class="relative flex items-center justify-between">
                                        <div>
                                            <span class="text-xs font-bold uppercase tracking-widest text-slate-400">Total à payer</span>
                                            <p class="text-sm text-slate-500 mt-0.5" x-text="cart.length + ' article(s)'"></p>
                                        </div>
                                        <div class="text-right">
                                            <span class="text-4xl font-black text-white tracking-tight" x-text="formatPrice(cartTotal)">0 FCFA</span>
                                        </div>
                                    </div>
                                </div>

                                {{-- Actions finales --}}
                                <div class="p-4 bg-white dark:bg-gray-800 grid grid-cols-5 gap-3 rounded-b-3xl">
                                    <button @click="clearCart()"
                                            :disabled="cart.length === 0"
                                            class="col-span-1 py-4 rounded-xl font-bold text-sm uppercase tracking-wider transition-all bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300 hover:bg-red-500 hover:text-white disabled:opacity-30 disabled:hover:bg-gray-100 dark:disabled:hover:bg-gray-700 disabled:hover:text-gray-600 border border-gray-200 dark:border-gray-600 flex items-center justify-center">
                                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                    </button>
                                    <button @click="processSale()"
                                            :disabled="processing || !canValidate"
                                            class="col-span-4 py-4 rounded-xl font-bold text-sm uppercase tracking-wider transition-all disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-3"
                                            style="background: linear-gradient(to right, #10b981, #14b8a6); color: white; box-shadow: 0 10px 15px -3px rgba(16, 185, 129, 0.3);"
                                            onmouseover="this.style.background='linear-gradient(to right, #059669, #0d9488)'"
                                            onmouseout="this.style.background='linear-gradient(to right, #10b981, #14b8a6)'"
                                            >
                                        <template x-if="!processing">
                                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        </template>
                                        <template x-if="processing">
                                            <svg class="w-6 h-6 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
                                        </template>
                                        <span x-text="processing ? 'Traitement...' : 'Valider le paiement'"></span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        {{-- Factures impayées (mode encaisser uniquement) --}}
                        <div x-show="activeTab === 'encaisser'" class="bg-white dark:bg-gray-800 rounded-3xl shadow-2xl border border-gray-200/50 dark:border-gray-700/50 flex flex-col overflow-hidden" style="max-height: calc(100vh - 180px);">
                            {{-- Header --}}
                            <div class="relative p-4" style="background: linear-gradient(to right, #064e3b, #065f46, #064e3b);">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-3">
                                        <div class="w-10 h-10 rounded-xl flex items-center justify-center" style="background: linear-gradient(to bottom right, #34d399, #14b8a6); box-shadow: 0 4px 14px rgba(52, 211, 153, 0.4);">
                                            <svg class="w-5 h-5" style="color: white;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                                        </div>
                                        <div>
                                            <h3 class="font-bold text-base" style="color: white;">Factures impayées</h3>
                                            <p class="text-xs" style="color: #a7f3d0;">Par ordre de création</p>
                                        </div>
                                    </div>
                                    <span class="px-3 py-1.5 rounded-lg text-sm font-bold" style="background: rgba(255,255,255,0.15); color: white; border: 1px solid rgba(255,255,255,0.2);" x-text="invoiceResults.length + ' facture(s)'"></span>
                                </div>
                            </div>

                            {{-- Liste --}}
                            <div class="flex-1 overflow-y-auto custom-scrollbar divide-y divide-gray-100 dark:divide-gray-700" style="overscroll-behavior: contain; min-height: 200px;">
                                {{-- Spinner --}}
                                <template x-if="invoiceSearching">
                                    <div class="flex items-center justify-center py-10">
                                        <svg class="w-8 h-8 animate-spin text-emerald-500" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
                                    </div>
                                </template>

                                {{-- Résultats --}}
                                <template x-for="inv in invoiceResults" :key="inv.id">
                                    <div class="p-4 cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/50 transition-colors"
                                         :class="selectedInvoice && selectedInvoice.id === inv.id ? 'bg-emerald-50 dark:bg-emerald-900/20' : ''"
                                         @click="selectInvoice(inv)">
                                        <div class="flex items-center justify-between gap-2 mb-1">
                                            <span class="font-bold text-gray-900 dark:text-white text-sm" x-text="inv.invoice_number"></span>
                                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase flex-shrink-0"
                                                  :class="inv.payment_status === 'partial' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400'"
                                                  x-text="inv.payment_status === 'partial' ? 'Partiel' : 'Non payé'"></span>
                                        </div>
                                        <p class="text-xs text-gray-500 dark:text-gray-400 truncate" x-text="inv.customer_name + ' — ' + inv.date"></p>
                                        <div class="flex items-center justify-between mt-2">
                                            <span class="text-xs text-gray-500">Total: <strong class="text-gray-700 dark:text-gray-300" x-text="formatPrice(inv.total)"></strong></span>
                                            <span class="text-sm text-red-500 font-bold" x-text="'Reste: ' + formatPrice(inv.remaining)"></span>
                                        </div>
                                    </div>
                                </template>

                                {{-- Vide --}}
                                <template x-if="!invoiceSearching && invoiceResults.length === 0">
                                    <div class="flex flex-col items-center justify-center h-full py-12 text-center">
                                        <div class="w-24 h-24 bg-gray-100 dark:bg-gray-700 rounded-full flex items-center justify-center mb-4">
                                            <svg class="w-12 h-12 text-gray-300 dark:text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                                        </div>
                                        <p class="font-semibold text-gray-500 dark:text-gray-400 text-lg" x-text="invoiceSearch.length > 0 ? 'Aucune facture trouvée' : 'Aucune facture impayée'"></p>
                                        <p class="text-sm text-gray-400 dark:text-gray-500 mt-1">Sélectionnez une facture pour l'encaisser</p>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </template>

        {{-- Opération envoyée juste avant une coupure : on ne sait pas si elle est passée --}}
        <div x-show="pending && pendingUnsure" x-cloak role="alertdialog" aria-modal="true" aria-labelledby="pos-pending-title"
             class="fixed inset-0 flex items-center justify-center p-4 bg-black/50" style="z-index:60;">
            <div class="bg-white dark:bg-gray-800 rounded-3xl shadow-2xl max-w-md w-full p-6 space-y-4">
                <h3 id="pos-pending-title" class="text-xl font-bold text-gray-900 dark:text-white">Connexion perdue</h3>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    On ne sait pas encore si <span x-text="pending?.type === 'invoice' ? 'cet encaissement' : 'cette vente'"></span> de
                    <strong x-text="formatPrice(pending?.amount)"></strong> <span x-text="pending?.type === 'invoice' ? 'est passé' : 'est passée'"></span>.
                </p>
                <p class="text-sm font-semibold" style="color:#92400e;">Ne recommencez pas l'opération : cliquez sur « Réessayer ». Elle ne sera jamais comptée deux fois.</p>
                <p x-show="pendingMessage" x-text="pendingMessage" class="text-sm font-semibold" style="color:#dc2626;"></p>
                <button type="button" @click="retryPending()" :disabled="pendingBusy" class="w-full py-3 px-4 rounded-xl font-semibold disabled:opacity-50" style="background:#7c3aed; color:#fff;"
                        x-text="pendingBusy ? 'Vérification...' : 'Réessayer'"></button>
                <button type="button" @click="abandonPending()" :disabled="pendingBusy" class="w-full py-2 text-sm font-semibold text-gray-500 disabled:opacity-50">Abandonner cette opération</button>
            </div>
        </div>

        {{-- Modal fermeture de caisse --}}
        <div x-show="showCloseModal" 
             x-transition:enter="transition ease-out duration-300"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-200"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-sm"
             @click.self="showCloseModal = false; closeResult = null">
            <div x-show="showCloseModal"
                 x-transition:enter="transition ease-out duration-300"
                 x-transition:enter-start="opacity-0 scale-95"
                 x-transition:enter-end="opacity-100 scale-100"
                 x-transition:leave="transition ease-in duration-200"
                 x-transition:leave-start="opacity-100 scale-100"
                 x-transition:leave-end="opacity-0 scale-95"
                 class="bg-white dark:bg-gray-800 rounded-3xl shadow-2xl max-w-md w-full overflow-hidden">
                
                <div class="bg-gradient-to-r from-violet-600 to-purple-600 p-6 text-white">
                    <h3 class="text-xl font-bold">Fermeture de Caisse</h3>
                    <p class="text-white/80 text-sm" x-text="closeResult ? 'Résultat du comptage' : 'Comptez les espèces en caisse'"></p>
                </div>
                
                <div class="p-6 space-y-6">

                    {{-- ═══ PHASE 1 : Clôture Aveugle — saisie du comptage ═══ --}}
                    <template x-if="!closeResult">
                        <div class="space-y-6">
                            {{-- Aucun montant ici : le total des ventes permettrait de déduire l'attendu --}}
                            <div>
                                <div class="bg-gray-50 dark:bg-gray-700 rounded-xl p-4 text-center">
                                    <p class="text-sm text-gray-500 dark:text-gray-400">Nombre de ventes</p>
                                    <p class="text-xl font-bold text-gray-900 dark:text-white" x-text="sessionStats.sales_count || 0"></p>
                                </div>
                            </div>

                            <div class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-xl p-4">
                                <div class="flex items-start gap-3">
                                    <svg class="w-5 h-5 text-amber-600 dark:text-amber-400 mt-0.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <p class="text-sm text-amber-700 dark:text-amber-300">
                                        <strong>Clôture aveugle :</strong> Comptez physiquement les espèces dans le tiroir-caisse avant de saisir le montant.
                                    </p>
                                </div>
                            </div>
                            
                            {{-- Montant compté --}}
                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Montant compté en caisse (FCFA)</label>
                                <input type="number" 
                                       x-model="closingAmount" 
                                       step="1"
                                       min="0"
                                       class="w-full px-4 py-3 bg-gray-50 dark:bg-gray-700 border-2 border-gray-200 dark:border-gray-600 rounded-xl focus:ring-4 focus:ring-violet-500/20 focus:border-violet-500 text-xl font-bold text-center text-gray-900 dark:text-white placeholder-gray-400 dark:placeholder-gray-500"
                                       placeholder="Saisissez le montant compté"
                                       autofocus>
                            </div>

                            <div class="flex gap-3">
                                <button @click="showCloseModal = false" 
                                        class="flex-1 py-3 px-4 rounded-xl font-semibold transition-all bg-gray-200 dark:bg-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-300 dark:hover:bg-gray-500">
                                    Annuler
                                </button>
                                <button @click="closeSession()" 
                                        :disabled="!closingAmount && closingAmount !== '0' && closingAmount !== 0"
                                        class="flex-1 py-3 px-4 rounded-xl font-semibold transition-all disabled:opacity-50 disabled:cursor-not-allowed"
                                        style="background: linear-gradient(to right, #ef4444, #e11d48); color: white; box-shadow: 0 10px 15px -3px rgba(239, 68, 68, 0.3);">
                                    Valider mon comptage
                                </button>
                            </div>
                        </div>
                    </template>

                    {{-- ═══ PHASE 2 : Résultats révélés après soumission ═══ --}}
                    <template x-if="closeResult">
                        <div class="space-y-4">
                            {{-- Détail complet --}}
                            <div class="grid grid-cols-2 gap-3">
                                <div class="bg-gray-50 dark:bg-gray-700 rounded-xl p-3 text-center">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">Fond de caisse</p>
                                    <p class="text-lg font-bold text-gray-900 dark:text-white" x-text="formatPrice(closeResult.opening_amount)"></p>
                                </div>
                                <div class="bg-gray-50 dark:bg-gray-700 rounded-xl p-3 text-center">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">Total ventes</p>
                                    <p class="text-lg font-bold text-green-600" x-text="formatPrice(closeResult.total_sales)"></p>
                                </div>
                                <div class="bg-gray-50 dark:bg-gray-700 rounded-xl p-3 text-center">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">Ventes espèces</p>
                                    <p class="text-lg font-bold text-violet-600" x-text="formatPrice(closeResult.cash_sales)"></p>
                                </div>
                                <div class="bg-gray-50 dark:bg-gray-700 rounded-xl p-3 text-center">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">Mobile money</p>
                                    <p class="text-lg font-bold" style="color:#ea580c;" x-text="formatPrice(closeResult.mobile_sales)"></p>
                                </div>
                                <div class="bg-gray-50 dark:bg-gray-700 rounded-xl p-3 text-center">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">Ventes carte</p>
                                    <p class="text-lg font-bold text-blue-600" x-text="formatPrice(closeResult.card_sales)"></p>
                                </div>
                                <div class="bg-gray-50 dark:bg-gray-700 rounded-xl p-3 text-center">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">Reste dû par les clients</p>
                                    <p class="text-lg font-bold" style="color:#e11d48;" x-text="formatPrice(closeResult.unpaid_sales)"></p>
                                </div>
                            </div>
                            <div x-show="closeResult.other_sales" class="flex justify-between items-center px-2 text-sm text-gray-600 dark:text-gray-400">
                                <span>Autres (épargne, virement)</span>
                                <span class="font-bold" x-text="formatPrice(closeResult.other_sales)"></span>
                            </div>

                            {{-- Comparaison aveugle --}}
                            <div class="border-t border-gray-200 dark:border-gray-700 pt-4 space-y-3">
                                <div class="flex justify-between items-center px-2">
                                    <span class="text-sm text-gray-600 dark:text-gray-400">Espèces attendues</span>
                                    <span class="text-lg font-bold text-gray-900 dark:text-white" x-text="formatPrice(closeResult.expected_cash)"></span>
                                </div>
                                <div class="flex justify-between items-center px-2">
                                    <span class="text-sm text-gray-600 dark:text-gray-400">Votre comptage</span>
                                    <span class="text-lg font-bold text-gray-900 dark:text-white" x-text="formatPrice(closeResult.counted)"></span>
                                </div>
                            </div>

                            {{-- Écart --}}
                            <div class="rounded-xl p-4 text-center"
                                 :class="Math.abs(closeResult.difference) < 1 
                                    ? 'bg-green-100 dark:bg-green-900/30 border-2 border-green-300 dark:border-green-700' 
                                    : 'bg-red-100 dark:bg-red-900/30 border-2 border-red-300 dark:border-red-700'">
                                <p class="text-sm font-medium mb-1"
                                   :class="Math.abs(closeResult.difference) < 1 
                                      ? 'text-green-700 dark:text-green-400' 
                                      : 'text-red-700 dark:text-red-400'">
                                    Écart de caisse
                                </p>
                                <p class="text-2xl font-black"
                                   :class="Math.abs(closeResult.difference) < 1 
                                      ? 'text-green-700 dark:text-green-400' 
                                      : 'text-red-700 dark:text-red-400'"
                                   x-text="Math.abs(closeResult.difference) < 1 
                                      ? '✓ Caisse juste' 
                                      : (closeResult.difference > 0 ? '+' : '-') + formatPrice(Math.abs(closeResult.difference))">
                                </p>
                                <p class="text-xs mt-1"
                                   :class="Math.abs(closeResult.difference) < 1 
                                      ? 'text-green-600 dark:text-green-500' 
                                      : 'text-red-600 dark:text-red-500'"
                                   x-show="Math.abs(closeResult.difference) >= 1"
                                   x-text="closeResult.difference > 0 ? 'Excédent de caisse' : 'Manquant de caisse'">
                                </p>
                            </div>

                            <button @click="showCloseModal = false; closeResult = null" 
                                    class="w-full py-3 px-4 rounded-xl font-semibold transition-all bg-gray-800 dark:bg-gray-200 text-white dark:text-gray-800 hover:bg-gray-700 dark:hover:bg-gray-300">
                                Fermer
                            </button>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        {{-- Modal succès vente --}}
        <div x-show="showSuccessModal" 
             x-transition:enter="transition ease-out duration-300"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-200"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-sm"
             @click.self="showSuccessModal = false">
            <div x-show="showSuccessModal"
                 x-transition:enter="transition ease-out duration-300"
                 x-transition:enter-start="opacity-0 scale-95"
                 x-transition:enter-end="opacity-100 scale-100"
                 class="bg-white dark:bg-gray-800 rounded-3xl shadow-2xl max-w-sm w-full p-8 text-center">
                
                <div class="w-20 h-20 bg-gradient-to-br from-green-400 to-emerald-500 rounded-full flex items-center justify-center mx-auto mb-6 shadow-lg shadow-green-500/30 animate-bounce">
                    <svg class="w-10 h-10 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/>
                    </svg>
                </div>
                
                <h3 class="text-2xl font-bold text-gray-900 dark:text-white mb-2" x-text="successTitle"></h3>
                <p class="text-gray-500 dark:text-gray-400 mb-4" x-text="lastCustomerName ? 'Client : ' + lastCustomerName : 'Transaction effectuée avec succès'"></p>
                
                {{-- Badge e-MCeF si certifié --}}
                <template x-if="lastEmcefResult && lastEmcefResult.success">
                    <div class="bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-700 rounded-xl p-3 mb-4">
                        <div class="flex items-center justify-center gap-2 text-emerald-700 dark:text-emerald-400">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                            </svg>
                            <span class="font-semibold text-sm">Certifiée e-MCeF DGI</span>
                        </div>
                        <div class="text-xs text-emerald-600 dark:text-emerald-300 mt-1" x-text="'NIM: ' + lastEmcefResult.nim"></div>
                    </div>
                </template>
                
                {{-- Alerte si erreur e-MCeF --}}
                <template x-if="lastEmcefResult && !lastEmcefResult.success && lastEmcefResult.error">
                    <div class="bg-amber-50 dark:bg-amber-900/30 border border-amber-200 dark:border-amber-700 rounded-xl p-3 mb-4">
                        <div class="flex items-center justify-center gap-2 text-amber-700 dark:text-amber-400">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                            </svg>
                            <span class="font-semibold text-sm">Erreur e-MCeF</span>
                        </div>
                        <div class="text-xs text-amber-600 dark:text-amber-300 mt-1" x-text="lastEmcefResult.error"></div>
                    </div>
                </template>
                
                <div class="bg-gray-50 dark:bg-gray-700 rounded-xl p-4 mb-4">
                    <p class="text-sm text-gray-500 dark:text-gray-400" x-text="lastIsPayment ? 'Montant reçu' : 'Total de la vente'"></p>
                    <p class="text-3xl font-bold text-green-600" x-text="formatPrice(lastSaleAmount)"></p>
                    <p class="text-xs text-gray-400 mt-1" x-text="lastInvoiceNumber ? 'Facture: ' + lastInvoiceNumber : ''"></p>
                </div>

                {{-- Vente entièrement à crédit : rien n'est encaissé --}}
                <template x-if="lastIsCredit">
                    <div class="bg-rose-50 dark:bg-rose-900/20 border border-rose-200 dark:border-rose-800 rounded-xl p-3 mb-4 flex items-center justify-between">
                        <span class="text-sm text-rose-700 dark:text-rose-400 font-semibold">0 F encaissé — reste à payer</span>
                        <span class="font-black text-base text-rose-600" x-text="formatPrice(lastRemaining)"></span>
                    </div>
                </template>

                {{-- Dette entièrement réglée --}}
                <template x-if="lastIsPayment && lastRemaining <= 0">
                    <div class="bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-700 rounded-xl p-3 mb-4 text-emerald-700 dark:text-emerald-400 font-semibold text-sm">La facture est soldée</div>
                </template>

                {{-- Info paiement partiel --}}
                <template x-if="lastRemaining > 0 && !lastIsCredit">
                    <div class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-700 rounded-xl p-3 mb-4">
                        <div class="flex items-center justify-center gap-2 text-amber-600 dark:text-amber-400 mb-2">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <span class="font-semibold text-sm">Paiement partiel</span>
                        </div>
                        <div class="flex justify-between text-sm">
                            <span class="text-amber-600 dark:text-amber-400" x-text="lastIsPayment ? 'Payé en tout :' : 'Payé :'"></span>
                            <span class="font-bold text-green-600" x-text="formatPrice(lastAmountPaid)"></span>
                        </div>
                        <div class="flex justify-between text-sm mt-1">
                            <span class="text-amber-600 dark:text-amber-400">Reste à payer :</span>
                            <span class="font-bold text-red-500" x-text="formatPrice(lastRemaining)"></span>
                        </div>
                    </div>
                </template>
                
                <button @click="showSuccessModal = false" 
                        class="w-full py-3 px-4 bg-gradient-to-r from-violet-600 to-purple-600 text-white rounded-xl font-semibold hover:from-violet-700 hover:to-purple-700 transition-all">
                    Continuer
                </button>
                <button @click="printCashReceipt()" 
                        class="w-full py-3 px-4 mt-2 bg-blue-600 text-white rounded-xl font-semibold hover:bg-blue-700 transition-all flex items-center justify-center gap-2">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path>
                    </svg>
                    Imprimer le ticket
                </button>
            </div>
        </div>

        {{-- Modal Rapport de Caisse --}}
        <div x-show="showReportModal" 
             x-transition:enter="transition ease-out duration-300"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-200"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-sm"
             @click.self="showReportModal = false"
             @keydown.escape.window="showReportModal = false">
            <div x-show="showReportModal"
                 x-transition:enter="transition ease-out duration-300"
                 x-transition:enter-start="opacity-0 scale-95"
                 x-transition:enter-end="opacity-100 scale-100"
                 class="bg-white dark:bg-gray-800 rounded-3xl shadow-2xl max-w-4xl w-full max-h-[90vh] overflow-hidden flex flex-col">
                
                {{-- Header du modal --}}
                <div class="bg-gradient-to-r from-violet-600 via-purple-600 to-fuchsia-600 p-6 text-white">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-4">
                            <div class="w-12 h-12 bg-white/20 backdrop-blur rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                                </svg>
                            </div>
                            <div>
                                <h2 class="text-xl font-bold">📊 Rapport de Caisse</h2>
                                <p class="text-white/80 text-sm">Session en cours</p>
                            </div>
                        </div>
                        <button @click="showReportModal = false" class="p-2 hover:bg-white/20 rounded-lg transition-colors">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>
                </div>

                {{-- Contenu du rapport --}}
                <div class="flex-1 overflow-y-auto p-6">
                    {{-- Chargement --}}
                    <template x-if="reportLoading">
                        <div class="flex items-center justify-center py-12">
                            <div class="animate-spin rounded-full h-12 w-12 border-b-2 border-violet-600"></div>
                        </div>
                    </template>

                    <template x-if="!reportLoading && reportData">
                        <div class="space-y-6">
                            {{-- Résumé principal --}}
                            <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                                <div class="bg-gradient-to-br from-green-50 to-emerald-50 dark:from-green-900/20 dark:to-emerald-900/20 rounded-2xl p-4 border border-green-200 dark:border-green-800">
                                    <div class="text-sm text-green-600 dark:text-green-400 font-medium">Total Ventes</div>
                                    <div class="text-2xl font-bold text-green-700 dark:text-green-300" x-text="formatPrice(reportData.summary?.total_sales)"></div>
                                </div>
                                <div class="bg-gradient-to-br from-blue-50 to-indigo-50 dark:from-blue-900/20 dark:to-indigo-900/20 rounded-2xl p-4 border border-blue-200 dark:border-blue-800">
                                    <div class="text-sm text-blue-600 dark:text-blue-400 font-medium">Nb. Ventes</div>
                                    <div class="text-2xl font-bold text-blue-700 dark:text-blue-300" x-text="reportData.summary?.sales_count || 0"></div>
                                </div>
                                <div class="bg-gradient-to-br from-purple-50 to-violet-50 dark:from-purple-900/20 dark:to-violet-900/20 rounded-2xl p-4 border border-purple-200 dark:border-purple-800">
                                    <div class="text-sm text-purple-600 dark:text-purple-400 font-medium">Panier Moyen</div>
                                    <div class="text-2xl font-bold text-purple-700 dark:text-purple-300" x-text="formatPrice(reportData.summary?.average_sale)"></div>
                                </div>
                                <div class="bg-gradient-to-br from-orange-50 to-amber-50 dark:from-orange-900/20 dark:to-amber-900/20 rounded-2xl p-4 border border-orange-200 dark:border-orange-800">
                                    <div class="text-sm text-orange-600 dark:text-orange-400 font-medium">En Caisse</div>
                                    <div class="text-2xl font-bold text-orange-700 dark:text-orange-300" x-text="formatPrice(reportData.summary?.cash_in_drawer)"></div>
                                </div>
                            </div>

                            {{-- Détail par mode de paiement --}}
                            <div class="bg-gray-50 dark:bg-gray-700/50 rounded-2xl p-5">
                                <h3 class="font-bold text-gray-800 dark:text-gray-200 mb-4 flex items-center gap-2">
                                    <svg class="w-5 h-5 text-violet-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/>
                                    </svg>
                                    Détail par Mode de Paiement
                                </h3>
                                <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                                    {{-- Espèces --}}
                                    <div class="bg-white dark:bg-gray-800 rounded-xl p-4 shadow-sm">
                                        <div class="flex items-center gap-2 mb-2">
                                            <span class="text-2xl">💵</span>
                                            <span class="font-medium text-gray-700 dark:text-gray-300">Espèces</span>
                                        </div>
                                        <div class="text-xl font-bold text-gray-900 dark:text-white" x-text="formatPrice(reportData.payment_stats?.cash?.total)"></div>
                                        <div class="text-sm text-gray-500" x-text="(reportData.payment_stats?.cash?.count || 0) + ' ventes'"></div>
                                        <div class="mt-2 bg-green-100 dark:bg-green-900/30 h-2 rounded-full overflow-hidden">
                                            <div class="bg-green-500 h-full rounded-full" :style="'width:' + (reportData.payment_stats?.cash?.percentage || 0) + '%'"></div>
                                        </div>
                                        <div class="text-xs text-gray-500 mt-1" x-text="(reportData.payment_stats?.cash?.percentage || 0).toFixed(1) + '%'"></div>
                                    </div>
                                    {{-- Carte --}}
                                    <div class="bg-white dark:bg-gray-800 rounded-xl p-4 shadow-sm">
                                        <div class="flex items-center gap-2 mb-2">
                                            <span class="text-2xl">💳</span>
                                            <span class="font-medium text-gray-700 dark:text-gray-300">Carte</span>
                                        </div>
                                        <div class="text-xl font-bold text-gray-900 dark:text-white" x-text="formatPrice(reportData.payment_stats?.card?.total)"></div>
                                        <div class="text-sm text-gray-500" x-text="(reportData.payment_stats?.card?.count || 0) + ' ventes'"></div>
                                        <div class="mt-2 bg-blue-100 dark:bg-blue-900/30 h-2 rounded-full overflow-hidden">
                                            <div class="bg-blue-500 h-full rounded-full" :style="'width:' + (reportData.payment_stats?.card?.percentage || 0) + '%'"></div>
                                        </div>
                                        <div class="text-xs text-gray-500 mt-1" x-text="(reportData.payment_stats?.card?.percentage || 0).toFixed(1) + '%'"></div>
                                    </div>
                                    {{-- Mobile --}}
                                    <div class="bg-white dark:bg-gray-800 rounded-xl p-4 shadow-sm">
                                        <div class="flex items-center gap-2 mb-2">
                                            <span class="text-2xl">📱</span>
                                            <span class="font-medium text-gray-700 dark:text-gray-300">Mobile</span>
                                        </div>
                                        <div class="text-xl font-bold text-gray-900 dark:text-white" x-text="formatPrice(reportData.payment_stats?.mobile?.total)"></div>
                                        <div class="text-sm text-gray-500" x-text="(reportData.payment_stats?.mobile?.count || 0) + ' ventes'"></div>
                                        <div class="mt-2 bg-purple-100 dark:bg-purple-900/30 h-2 rounded-full overflow-hidden">
                                            <div class="bg-purple-500 h-full rounded-full" :style="'width:' + (reportData.payment_stats?.mobile?.percentage || 0) + '%'"></div>
                                        </div>
                                        <div class="text-xs text-gray-500 mt-1" x-text="(reportData.payment_stats?.mobile?.percentage || 0).toFixed(1) + '%'"></div>
                                    </div>
                                    {{-- Mixte --}}
                                    <div class="bg-white dark:bg-gray-800 rounded-xl p-4 shadow-sm">
                                        <div class="flex items-center gap-2 mb-2">
                                            <span class="text-2xl">🔀</span>
                                            <span class="font-medium text-gray-700 dark:text-gray-300">Mixte</span>
                                        </div>
                                        <div class="text-xl font-bold text-gray-900 dark:text-white" x-text="formatPrice(reportData.payment_stats?.mixed?.total)"></div>
                                        <div class="text-sm text-gray-500" x-text="(reportData.payment_stats?.mixed?.count || 0) + ' ventes'"></div>
                                        <div class="mt-2 bg-orange-100 dark:bg-orange-900/30 h-2 rounded-full overflow-hidden">
                                            <div class="bg-orange-500 h-full rounded-full" :style="'width:' + (reportData.payment_stats?.mixed?.percentage || 0) + '%'"></div>
                                        </div>
                                        <div class="text-xs text-gray-500 mt-1" x-text="(reportData.payment_stats?.mixed?.percentage || 0).toFixed(1) + '%'"></div>
                                    </div>
                                </div>
                            </div>

                            {{-- Top Produits --}}
                            <div class="bg-gray-50 dark:bg-gray-700/50 rounded-2xl p-5">
                                <h3 class="font-bold text-gray-800 dark:text-gray-200 mb-4 flex items-center gap-2">
                                    <svg class="w-5 h-5 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                                    </svg>
                                    Top 10 Produits
                                </h3>
                                <div class="overflow-x-auto">
                                    <table class="w-full">
                                        <thead>
                                            <tr class="text-left text-sm text-gray-500 dark:text-gray-400">
                                                <th class="pb-3 font-medium">#</th>
                                                <th class="pb-3 font-medium">Produit</th>
                                                <th class="pb-3 font-medium text-center">Qté</th>
                                                <th class="pb-3 font-medium text-right">Total</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-200 dark:divide-gray-600">
                                            <template x-for="(product, index) in (reportData.top_products || [])" :key="index">
                                                <tr class="text-gray-700 dark:text-gray-300">
                                                    <td class="py-2">
                                                        <span class="w-6 h-6 flex items-center justify-center bg-violet-100 dark:bg-violet-900/30 text-violet-600 dark:text-violet-400 rounded-full text-xs font-bold" x-text="index + 1"></span>
                                                    </td>
                                                    <td class="py-2 font-medium" x-text="product.name"></td>
                                                    <td class="py-2 text-center" x-text="product.quantity"></td>
                                                    <td class="py-2 text-right font-semibold" x-text="formatPrice(product.total)"></td>
                                                </tr>
                                            </template>
                                            <template x-if="!reportData.top_products || reportData.top_products.length === 0">
                                                <tr>
                                                    <td colspan="4" class="py-6 text-center text-gray-500 dark:text-gray-400">Aucune vente enregistrée</td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            {{-- Liste des ventes --}}
                            <div class="bg-gray-50 dark:bg-gray-700/50 rounded-2xl p-5">
                                <h3 class="font-bold text-gray-800 dark:text-gray-200 mb-4 flex items-center gap-2">
                                    <svg class="w-5 h-5 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                                    </svg>
                                    Détail des Ventes
                                </h3>
                                <div class="overflow-x-auto max-h-60">
                                    <table class="w-full text-sm">
                                        <thead class="sticky top-0 bg-gray-50 dark:bg-gray-700">
                                            <tr class="text-left text-gray-500 dark:text-gray-400">
                                                <th class="pb-2 font-medium">Heure</th>
                                                <th class="pb-2 font-medium">N° Ticket</th>
                                                <th class="pb-2 font-medium text-center">Articles</th>
                                                <th class="pb-2 font-medium">Paiement</th>
                                                <th class="pb-2 font-medium text-right">Montant</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-200 dark:divide-gray-600">
                                            <template x-for="sale in (reportData.sales || [])" :key="sale.id">
                                                <tr class="text-gray-700 dark:text-gray-300">
                                                    <td class="py-2" x-text="formatDate(sale.created_at).split(' ')[1]"></td>
                                                    <td class="py-2 font-mono text-xs"><span x-text="'#' + sale.id"></span><span x-show="sale.credited" class="ml-1 font-sans text-red-600 dark:text-red-400">Annulée par avoir</span></td>
                                                    <td class="py-2 text-center" x-text="sale.items_count"></td>
                                                    <td class="py-2">
                                                        <span class="px-2 py-1 rounded-full text-xs font-medium"
                                                              :class="{
                                                                  'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400': sale.payment_method === 'cash',
                                                                  'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400': sale.payment_method === 'card',
                                                                  'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400': sale.payment_method === 'mobile',
                                                                  'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-400': sale.payment_method === 'mixed'
                                                              }"
                                                              x-text="sale.payment_label">
                                                        </span>
                                                    </td>
                                                    <td class="py-2 text-right font-semibold" :class="sale.credited && 'line-through opacity-50'" x-text="formatPrice(sale.total)"></td>
                                                </tr>
                                            </template>
                                            <template x-if="!reportData.sales || reportData.sales.length === 0">
                                                <tr>
                                                    <td colspan="5" class="py-6 text-center text-gray-500 dark:text-gray-400">Aucune vente</td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- Encaissements factures -->
                            <template x-if="reportData.collections && reportData.collections.length > 0">
                                <div class="bg-white dark:bg-gray-800 rounded-2xl border border-gray-200 dark:border-gray-700 p-4">
                                    <h3 class="text-lg font-semibold text-gray-800 dark:text-gray-200 mb-3 flex items-center gap-2">
                                        <svg class="w-5 h-5 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2z"/>
                                        </svg>
                                        Encaissements Factures
                                    </h3>
                                    <div class="overflow-x-auto max-h-60">
                                        <table class="w-full text-sm">
                                            <thead class="sticky top-0 bg-gray-50 dark:bg-gray-700">
                                                <tr class="text-left text-gray-500 dark:text-gray-400">
                                                    <th class="pb-2 font-medium">Heure</th>
                                                    <th class="pb-2 font-medium">N° Facture</th>
                                                    <th class="pb-2 font-medium">Client</th>
                                                    <th class="pb-2 font-medium">Paiement</th>
                                                    <th class="pb-2 font-medium text-right">Montant</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-gray-200 dark:divide-gray-600">
                                                <template x-for="col in reportData.collections" :key="col.id">
                                                    <tr class="text-gray-700 dark:text-gray-300">
                                                        <td class="py-2" x-text="formatDate(col.created_at).split(' ')[1]"></td>
                                                        <td class="py-2 font-mono text-xs" x-text="col.invoice_number"></td>
                                                        <td class="py-2 text-xs" x-text="col.customer_name"></td>
                                                        <td class="py-2">
                                                            <span class="px-2 py-1 rounded-full text-xs font-medium"
                                                                  :class="{
                                                                      'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400': col.payment_method === 'cash',
                                                                      'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400': col.payment_method === 'card',
                                                                      'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400': col.payment_method === 'mobile'
                                                                  }"
                                                                  x-text="col.payment_label">
                                                            </span>
                                                        </td>
                                                        <td class="py-2 text-right font-semibold" x-text="formatPrice(col.amount)"></td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>

                {{-- Footer avec boutons d'export --}}
                <div class="border-t border-gray-200 dark:border-gray-700 p-4 bg-gray-50 dark:bg-gray-800/50">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="text-sm text-gray-500 dark:text-gray-400">
                            <span x-show="reportData?.session">Session ouverte le <span x-text="formatDate(reportData?.session?.opened_at)"></span></span>
                        </div>
                        <div class="flex gap-3">
                            <button @click="downloadExcel()" 
                                    class="px-4 py-2 bg-green-600 hover:bg-green-700 text-white rounded-xl font-medium flex items-center gap-2 transition-colors">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                                </svg>
                                Export Excel
                            </button>
                            <button @click="downloadPdf()" 
                                    class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-xl font-medium flex items-center gap-2 transition-colors">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                                </svg>
                                Export PDF
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <style>
        @keyframes fade-in {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .animate-fade-in {
            animation: fade-in 0.3s ease-out;
        }

        /* Mode plein écran / kiosque */
        :fullscreen {
            background: linear-gradient(135deg, #f5f7fa 0%, #e4e9f2 100%);
        }
        
        :fullscreen .fi-topbar,
        :fullscreen .fi-sidebar,
        :fullscreen .fi-sidebar-nav,
        :fullscreen header.fi-header,
        :fullscreen nav[aria-label="Breadcrumbs"] {
            display: none !important;
        }
        
        :fullscreen .fi-main {
            padding: 0 !important;
            max-width: 100% !important;
        }
        
        :fullscreen .fi-page {
            padding: 1rem !important;
        }

        /* Styles dark mode plein écran */
        .dark:fullscreen {
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%);
        }

        /* Animation pour les boutons son/fullscreen */
        @keyframes pulse-ring {
            0% { transform: scale(0.8); opacity: 1; }
            100% { transform: scale(1.5); opacity: 0; }
        }
        
        .sound-pulse::before {
            content: '';
            position: absolute;
            inset: 0;
            border-radius: inherit;
            background: rgba(255,255,255,0.3);
            animation: pulse-ring 0.5s ease-out;
        }
    </style>

    <script>
        function cashRegister(companyId, canSell, canCollect, canCreateCustomer, userId) {
            return {
                // Company ID pour les requêtes API
                companyId: companyId,

                // Permissions
                canSell: canSell,
                canCollect: canCollect,
                
                // État de la session
                sessionOpen: false,
                openingAmount: '',
                closingAmount: '',
                closeResult: null,
                sessionStats: {
                    amounts_hidden: true,
                    opening_amount: 0,
                    total_sales: 0,
                    sales_count: 0,
                    cash_sales: 0,
                    card_sales: 0,
                    mobile_sales: 0,
                    cash_in_drawer: 0
                },
                
                // Headers communs pour les requêtes
                getHeaders() {
                    const headers = {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                    };
                    if (this.companyId) {
                        headers['X-Company-Id'] = this.companyId;
                    }
                    return headers;
                },
                
                // Recherche et produits
                searchQuery: '',
                scanMessage: '',
                products: [],
                
                // Panier
                cart: [],
                discountValue: 0,
                paymentMethod: 'cash',
                receivedAmount: '',
                isPartialPayment: false,
                amountPaid: '',
                isCreditSale: false,
                deliveryStatus: 'delivered',
                selectedCustomer: null,
                customerSearch: '',
                customerResults: [],
                savingsAmount: '',
                processing: false,
                mixedCard: '',
                mixedMobile: '',

                // Nouveau client
                canCreateCustomer: canCreateCustomer,
                showNewCustomer: false,
                newCustomerName: '',
                newCustomerPhone: '',
                newCustomerError: '',
                creatingCustomer: false,

                // Connexion : opération dont on attend la réponse
                offline: !navigator.onLine,
                pending: null,
                pendingUnsure: false,
                pendingBusy: false,
                pendingMessage: '',
                closeUnsure: false,
                
                // Scanner
                scannerActive: false,
                html5QrCode: null,
                
                // Modals
                showCloseModal: false,
                showSuccessModal: false,
                showReportModal: false,
                lastSaleAmount: 0,
                lastSaleDbId: null,
                lastInvoiceNumber: null,
                lastEmcefResult: null,
                lastAmountPaid: 0,
                lastRemaining: 0,
                lastIsPayment: false, // encaissement d'une facture, et non une vente
                lastCustomerName: null,

                // Données du rapport
                reportData: null,
                reportLoading: false,
                sessionHistory: [],

                // Onglet actif: 'vente' ou 'encaisser' (défaut = premier onglet disponible)
                activeTab: canSell ? 'vente' : (canCollect ? 'encaisser' : 'vente'),

                // Encaissement facture
                invoiceSearch: '',
                invoiceResults: [],
                invoiceSearching: false,
                selectedInvoice: null,
                invoicePaymentMethod: 'cash',
                invoiceAmount: '',
                invoiceProcessing: false,

                // Mode plein écran & sons
                isFullscreen: false,
                soundEnabled: true,
                audioContext: null,
                
                // Initialisation
                async init() {
                    window.addEventListener('offline', () => this.offline = true);
                    window.addEventListener('online', () => this.offline = false);
                    // Page rechargée avant la réponse du serveur : il faut d'abord savoir
                    this.pending = this.readPending();
                    this.pendingUnsure = !!this.pending;
                    await this.checkSession();
                    await this.loadProducts();
                    // Onglet + client pré-remplis via l'URL (ex: depuis la page Créances clients)
                    const params = new URLSearchParams(window.location.search);
                    if (params.get('tab') === 'encaisser' && this.canCollect) {
                        this.activeTab = 'encaisser';
                        const client = params.get('client');
                        if (client) this.invoiceSearch = client;
                    }
                    // Précharger les factures impayées si on est sur l'onglet encaissement
                    if (this.activeTab === 'encaisser') this.searchInvoices();
                    this.initAudio();
                    this.checkFullscreen();
                    
                    // Écouter les changements de plein écran
                    document.addEventListener('fullscreenchange', () => this.checkFullscreen());
                    document.addEventListener('webkitfullscreenchange', () => this.checkFullscreen());
                    
                    // Charger les préférences sauvegardées
                    this.soundEnabled = localStorage.getItem('pos_sound') !== 'false';
                },

                // Initialiser le contexte audio
                initAudio() {
                    try {
                        this.audioContext = new (window.AudioContext || window.webkitAudioContext)();
                    } catch (e) {
                        console.warn('Audio non disponible');
                    }
                },

                // Jouer un son de bip (scan)
                playBeep(frequency = 800, duration = 100, type = 'sine') {
                    if (!this.soundEnabled || !this.audioContext) return;
                    
                    try {
                        const oscillator = this.audioContext.createOscillator();
                        const gainNode = this.audioContext.createGain();
                        
                        oscillator.connect(gainNode);
                        gainNode.connect(this.audioContext.destination);
                        
                        oscillator.frequency.value = frequency;
                        oscillator.type = type;
                        
                        gainNode.gain.setValueAtTime(0.3, this.audioContext.currentTime);
                        gainNode.gain.exponentialRampToValueAtTime(0.01, this.audioContext.currentTime + duration / 1000);
                        
                        oscillator.start(this.audioContext.currentTime);
                        oscillator.stop(this.audioContext.currentTime + duration / 1000);
                    } catch (e) {
                        console.warn('Erreur audio:', e);
                    }
                },

                // Son de succès (double bip aigu)
                playSuccess() {
                    this.playBeep(880, 100);
                    setTimeout(() => this.playBeep(1100, 150), 120);
                },

                // Impression ticket de caisse
                printCashReceipt() {
                    if (!this.lastSaleDbId) return;
                    const url = '/sales/' + this.lastSaleDbId + '/receipt?print=1';
                    const printWindow = window.open(url, '_blank', 'width=350,height=700,scrollbars=yes');
                    if (!printWindow) {
                        window.open(url, '_blank');
                    }
                },

                // Son d'erreur (bip grave)
                playError() {
                    this.playBeep(300, 300, 'square');
                },

                // Son d'ajout au panier
                playAddToCart() {
                    this.playBeep(600, 80);
                },

                // Son de scan
                playScan() {
                    this.playBeep(1000, 50);
                    setTimeout(() => this.playBeep(1200, 50), 60);
                },

                // Toggle son
                toggleSound() {
                    this.soundEnabled = !this.soundEnabled;
                    localStorage.setItem('pos_sound', this.soundEnabled);
                    if (this.soundEnabled) {
                        this.playBeep(800, 100);
                    }
                },

                // Vérifier l'état plein écran
                checkFullscreen() {
                    this.isFullscreen = !!(document.fullscreenElement || document.webkitFullscreenElement);
                },

                // Toggle plein écran
                async toggleFullscreen() {
                    try {
                        if (!this.isFullscreen) {
                            const elem = document.documentElement;
                            if (elem.requestFullscreen) {
                                await elem.requestFullscreen();
                            } else if (elem.webkitRequestFullscreen) {
                                await elem.webkitRequestFullscreen();
                            }
                        } else {
                            if (document.exitFullscreen) {
                                await document.exitFullscreen();
                            } else if (document.webkitExitFullscreen) {
                                await document.webkitExitFullscreen();
                            }
                        }
                    } catch (e) {
                        console.warn('Plein écran non disponible:', e);
                    }
                },
                
                // Vérifier si une session est ouverte
                async checkSession() {
                    try {
                        const response = await fetch('/api/pos/session/check', {
                            headers: this.getHeaders()
                        });
                        const data = await response.json();
                        this.sessionOpen = data.open;
                        if (data.open && data.session) {
                            this.sessionStats = data.session;
                        }
                    } catch (error) {
                        console.error('Erreur vérification session:', error);
                    }
                },
                
                // Envoie une opération et dit clairement ce qui s'est passé :
                // { success, ... } = le serveur a répondu ; { unsure } = on ne sait pas ; { expired } = à reconnecter
                async send(url, body, method = 'POST') {
                    const abort = new AbortController();
                    const timer = setTimeout(() => abort.abort(), 60000);
                    try {
                        const response = await fetch(url, {
                            method,
                            headers: this.getHeaders(),
                            body: body ? JSON.stringify(body) : undefined,
                            signal: abort.signal
                        });
                        if ([401, 419].includes(response.status)) return { success: false, expired: true };
                        const data = await response.json();
                        if (data && data.success !== undefined) return data;
                        if (response.status < 500) return { success: false, message: data?.message };
                    } catch (error) {
                        console.error('Pas de réponse du serveur:', error);
                    } finally {
                        clearTimeout(timer);
                    }
                    return { success: false, unsure: true };
                },

                expiredMessage: 'Votre session de connexion a expiré. Rechargez la page et reconnectez-vous.',

                // Ouvrir la session
                async openSession() {
                    try {
                        const data = await this.send('/api/pos/session/open', {
                            opening_amount: parseFloat(this.openingAmount) || 0
                        });
                        if (data.success) {
                            this.playSuccess();
                            this.sessionOpen = true;
                            this.sessionStats = data.session;
                        } else {
                            this.playError();
                            // Déjà ouverte (ailleurs, ou juste avant une coupure) : on la reprend
                            if (!data.unsure && !data.expired) await this.checkSession();
                            if (!this.sessionOpen) {
                                alert(data.unsure ? 'Connexion perdue : la caisse n\'a pas pu être ouverte. Vérifiez Internet, puis réessayez.'
                                    : data.expired ? this.expiredMessage : (data.message || 'La caisse n\'a pas pu être ouverte.'));
                            }
                        }
                    } catch (error) {
                        this.playError();
                        console.error('Erreur ouverture session:', error);
                    }
                },
                
                // Fermer la session (clôture aveugle)
                async closeSession() {
                    try {
                        const data = await this.send('/api/pos/session/close', {
                            closing_amount: parseFloat(this.closingAmount) || 0
                        });
                        if (data.success) {
                            this.playSuccess();
                            // Phase 2 : afficher les résultats de la clôture aveugle
                            this.closeResult = data.blind_count_result || {
                                opening_amount: 0,
                                total_sales: 0,
                                cash_sales: 0,
                                card_sales: 0,
                                mobile_sales: 0,
                                other_sales: 0,
                                unpaid_sales: 0,
                                expected_cash: 0,
                                counted: parseFloat(this.closingAmount) || 0,
                                difference: data.difference || 0,
                            };
                            // Réinitialiser la session
                            this.closeUnsure = false;
                            this.sessionOpen = false;
                            this.openingAmount = '';
                            this.closingAmount = '';
                            this.cart = [];
                        } else {
                            this.playError();
                            if (data.unsure) {
                                this.closeUnsure = true;
                                alert('Connexion perdue : on ne sait pas si la caisse est fermée. Vérifiez Internet, puis validez à nouveau votre comptage.');
                                return;
                            }
                            if (data.expired) return alert(this.expiredMessage);
                            if (this.closeUnsure) {
                                // Le premier envoi était bien arrivé
                                await this.checkSession();
                                if (!this.sessionOpen) {
                                    this.closeUnsure = false;
                                    this.showCloseModal = false;
                                    this.openingAmount = '';
                                    this.closingAmount = '';
                                    this.cart = [];
                                    return alert('La caisse est bien fermée. Le résultat du comptage est dans « Historique sessions ».');
                                }
                            }
                            alert(data.message || 'Erreur lors de la fermeture');
                        }
                    } catch (error) {
                        this.playError();
                        console.error('Erreur fermeture session:', error);
                    }
                },
                
                // Charger les produits
                async loadProducts() {
                    try {
                        const response = await fetch('/api/pos/products', {
                            headers: this.getHeaders(),
                            cache: 'no-store'
                        });
                        this.products = await response.json();
                    } catch (error) {
                        console.error('Erreur chargement produits:', error);
                    }
                },
                
                // Rechercher des produits
                async searchProducts() {
                    if (this.searchQuery.length < 1) {
                        await this.loadProducts();
                        return;
                    }
                    try {
                        const response = await fetch(`/api/pos/products/search?q=${encodeURIComponent(this.searchQuery)}`, {
                            headers: this.getHeaders(),
                            cache: 'no-store'
                        });
                        this.products = await response.json();
                    } catch (error) {
                        console.error('Erreur recherche:', error);
                    }
                },
                
                // Gérer l'entrée code-barres
                async handleBarcodeEnter() {
                    if (this.searchQuery.length > 5) {
                        try {
                            const response = await fetch(`/api/pos/products/barcode/${encodeURIComponent(this.searchQuery)}`, {
                                headers: this.getHeaders(),
                                cache: 'no-store'
                            });
                            const product = await response.json();
                            if (product && product.id && product.quantity > 0) {
                                this.playScan();
                                this.addToCart(product);
                                this.searchQuery = '';
                                this.scanMessage = '';
                                this.loadProducts();
                            } else {
                                this.playError();
                                // Le code reste sélectionné : le prochain scan le remplace
                                this.$refs.search?.select();
                                if (product && product.id) {
                                    this.scanMessage = `${product.name} : plus de stock dans cette boutique.`;
                                } else if (/\d/.test(this.searchQuery)) {
                                    this.scanMessage = `Aucun produit avec le code ${this.searchQuery}. Ajoutez ce code sur la fiche du produit.`;
                                }
                            }
                        } catch (error) {
                            this.playError();
                            console.error('Erreur code-barres:', error);
                        }
                    }
                },
                
                // Toggle scanner
                async toggleScanner() {
                    if (this.scannerActive) {
                        this.stopScanner();
                    } else {
                        await this.startScanner();
                    }
                },
                
                // Démarrer le scanner avec html5-qrcode
                async startScanner() {
                    try {
                        // Charger la librairie html5-qrcode si pas déjà chargée
                        if (!window.Html5Qrcode) {
                            await this.loadScript('https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js');
                        }

                        // Créer l'instance du scanner
                        this.html5QrCode = new Html5Qrcode("scanner-video");
                        
                        const config = {
                            fps: 10,
                            qrbox: { width: 250, height: 100 },
                            aspectRatio: 1.777778,
                            formatsToSupport: [
                                Html5QrcodeSupportedFormats.EAN_13,
                                Html5QrcodeSupportedFormats.EAN_8,
                                Html5QrcodeSupportedFormats.UPC_A,
                                Html5QrcodeSupportedFormats.UPC_E,
                                Html5QrcodeSupportedFormats.CODE_128,
                                Html5QrcodeSupportedFormats.CODE_39,
                                Html5QrcodeSupportedFormats.CODE_93,
                                Html5QrcodeSupportedFormats.CODABAR,
                                Html5QrcodeSupportedFormats.ITF,
                                Html5QrcodeSupportedFormats.QR_CODE
                            ]
                        };

                        await this.html5QrCode.start(
                            { facingMode: "environment" },
                            config,
                            async (decodedText, decodedResult) => {
                                // Code-barres détecté !
                                this.playScan();
                                this.searchQuery = decodedText;
                                await this.handleBarcodeEnter();
                                
                                // Pause courte pour éviter les scans multiples
                                this.html5QrCode.pause(true);
                                setTimeout(() => {
                                    if (this.html5QrCode && this.scannerActive) {
                                        this.html5QrCode.resume();
                                    }
                                }, 1500);
                            },
                            (errorMessage) => {
                                // Ignorer les erreurs de scan (pas de code détecté)
                            }
                        );
                        
                        this.scannerActive = true;
                        
                    } catch (error) {
                        console.error('Erreur scanner:', error);
                        if (error.includes && error.includes('NotAllowedError')) {
                            alert('Accès à la caméra refusé. Veuillez autoriser l\'accès à la caméra dans les paramètres de votre navigateur.');
                        } else if (error.includes && error.includes('NotFoundError')) {
                            alert('Aucune caméra détectée sur cet appareil.');
                        } else {
                            alert('Scanner non disponible : ' + (error.message || error) + '\nUtilisez la saisie manuelle du code-barres.');
                        }
                    }
                },

                // Charger un script externe
                loadScript(src) {
                    return new Promise((resolve, reject) => {
                        const script = document.createElement('script');
                        script.src = src;
                        script.onload = resolve;
                        script.onerror = reject;
                        document.head.appendChild(script);
                    });
                },
                
                // Arrêter le scanner
                async stopScanner() {
                    try {
                        if (this.html5QrCode) {
                            await this.html5QrCode.stop();
                            this.html5QrCode.clear();
                            this.html5QrCode = null;
                        }
                    } catch (error) {
                        console.error('Erreur arrêt scanner:', error);
                    }
                    this.scannerActive = false;
                },
                
                // Ajouter au panier
                addToCart(product) {
                    const existingIndex = this.cart.findIndex(item => item.id === product.id);
                    if (existingIndex >= 0) {
                        if (this.cart[existingIndex].quantity < product.quantity) {
                            this.cart[existingIndex].quantity++;
                            this.playAddToCart();
                        } else {
                            this.playError();
                        }
                    } else {
                        this.cart.push({
                            id: product.id,
                            name: product.name,
                            price: parseFloat(product.selling_price),
                            tax: parseFloat(product.tax_specific) || 0,
                            quantity: 1,
                            max_quantity: product.quantity
                        });
                        this.playAddToCart();
                    }
                },
                
                // Incrémenter quantité
                incrementItem(index) {
                    if (this.cart[index].quantity < this.cart[index].max_quantity) {
                        this.cart[index].quantity++;
                    }
                },
                
                // Décrémenter quantité
                decrementItem(index) {
                    if (this.cart[index].quantity > 1) {
                        this.cart[index].quantity--;
                    } else {
                        this.removeItem(index);
                    }
                },
                
                // Supprimer du panier
                removeItem(index) {
                    this.cart.splice(index, 1);
                },
                
                // Recherche / sélection client (pour épargne)
                async searchCustomers() {
                    const q = this.customerSearch.trim();
                    if (q.length < 1) { this.customerResults = []; return; }
                    try {
                        const res = await fetch('/api/pos/customers/search?q=' + encodeURIComponent(q), { headers: this.getHeaders() });
                        this.customerResults = res.ok ? await res.json() : [];
                    } catch (e) { this.customerResults = []; }
                },
                selectCustomer(c) {
                    this.selectedCustomer = c;
                    this.customerSearch = '';
                    this.customerResults = [];
                    this.savingsAmount = '';
                },
                openNewCustomer() {
                    const typed = this.customerSearch.trim();
                    const isPhone = /^[+\d\s.-]+$/.test(typed);
                    this.newCustomerName = isPhone ? '' : typed;
                    this.newCustomerPhone = isPhone ? typed : '';
                    this.newCustomerError = '';
                    this.customerResults = [];
                    this.showNewCustomer = true;
                },
                async createCustomer() {
                    if (this.creatingCustomer || !this.newCustomerName.trim()) return;
                    this.creatingCustomer = true;
                    this.newCustomerError = '';
                    const data = await this.send('/api/pos/customers', { name: this.newCustomerName, phone: this.newCustomerPhone });
                    this.creatingCustomer = false;
                    if (data.success) {
                        this.showNewCustomer = false;
                        this.selectCustomer(data.customer);
                    } else {
                        this.newCustomerError = data.unsure ? 'Connexion perdue : cherchez d\'abord ce client, il a peut-être été ajouté.'
                            : data.expired ? this.expiredMessage : (data.message || 'Le client n\'a pas pu être ajouté.');
                    }
                },
                clearCustomer() {
                    this.selectedCustomer = null;
                    this.savingsAmount = '';
                },

                // Vider le panier
                clearCart() {
                    this.cart = [];
                    this.discountValue = 0;
                    // Chaque client repart sur « Espèces » : garder le mode précédent fausse la caisse
                    this.paymentMethod = 'cash';
                    this.mixedCard = '';
                    this.mixedMobile = '';
                    this.showNewCustomer = false;
                    this.receivedAmount = '';
                    this.isPartialPayment = false;
                    this.amountPaid = '';
                    this.isCreditSale = false;
                    this.deliveryStatus = 'delivered';
                    this.selectedCustomer = null;
                    this.customerSearch = '';
                    this.customerResults = [];
                    this.savingsAmount = '';
                },
                
                // Sous-total (avant remise)
                get cartSubtotal() {
                    return this.toFrancs(this.cart.reduce((total, item) => total + ((item.price + item.tax) * item.quantity), 0));
                },

                // Part sur laquelle porte la remise (la taxe spécifique n'est pas remisée)
                get discountBase() {
                    return this.cart.reduce((total, item) => total + (item.price * item.quantity), 0);
                },

                // Arrondi au franc, comme le serveur
                toFrancs(amount) {
                    return Math.round(Math.round(amount * 100) / 100);
                },

                // Montant de la remise (FCFA), plafonné à ce qui peut être remisé
                get discountAmount() {
                    const v = Math.max(0, parseFloat(this.discountValue) || 0);
                    return Math.min(Math.round(v), Math.floor(this.discountBase));
                },

                // Total à payer (après remise)
                get cartTotal() {
                    const full = this.cart.reduce((total, item) => total + ((item.price + item.tax) * item.quantity), 0);
                    return Math.max(0, this.toFrancs(full - this.discountAmount));
                },

                // Calcul du rendu monnaie (Relicat)
                get changeAmount() {
                    if (!this.receivedAmount) return 0;
                    return parseFloat(this.receivedAmount) - this.cashDue;
                },

                // Épargne utilisée par le client
                get savingsUsed() {
                    if (!this.selectedCustomer) return 0;
                    return Math.max(0, Math.min(parseFloat(this.savingsAmount) || 0, this.selectedCustomer.savings_balance, this.cartTotal));
                },

                // À payer une fois l'épargne déduite
                get amountDue() {
                    return Math.max(0, this.cartTotal - this.savingsUsed);
                },

                // Ce que le client règle maintenant
                get payingNow() {
                    if (this.isCreditSale) return 0;
                    return this.isPartialPayment ? (parseFloat(this.amountPaid) || 0) : this.amountDue;
                },

                // Paiement mixte : les espèces sont le reste
                get mixedCash() {
                    return this.payingNow - (parseFloat(this.mixedCard) || 0) - (parseFloat(this.mixedMobile) || 0);
                },

                get mixedError() {
                    if (this.paymentMethod !== 'mixed' || this.isCreditSale || this.payingNow <= 0) return '';
                    const card = parseFloat(this.mixedCard) || 0, mobile = parseFloat(this.mixedMobile) || 0;
                    if (card < 0 || mobile < 0) return 'Un montant ne peut pas être négatif.';
                    if (card + mobile <= 0) return 'Indiquez la part payée par mobile money ou par carte.';
                    if (this.mixedCash < 0) return 'C\'est plus que le montant à payer.';
                    return '';
                },

                // Part attendue en espèces, pour calculer la monnaie
                get cashDue() {
                    if (this.paymentMethod === 'cash') return this.payingNow;
                    return this.paymentMethod === 'mixed' ? Math.max(0, this.mixedCash) : 0;
                },

                // Il restera une dette, et personne n'est désigné
                get needsCustomer() {
                    return this.cart.length > 0 && !this.selectedCustomer && this.payingNow < this.amountDue
                        && (this.isCreditSale || (this.isPartialPayment && this.payingNow > 0));
                },

                get canValidate() {
                    if (this.cart.length === 0 || this.needsCustomer || this.mixedError) return false;
                    if (this.isPartialPayment && (this.payingNow <= 0 || this.payingNow > this.amountDue)) return false;
                    if (!this.isPartialPayment && !this.isCreditSale && this.cashDue > 0 && this.receivedAmount && this.changeAmount < 0) return false;
                    return true;
                },

                // ── Opérations protégées contre les coupures ──
                pendingKey: `pos_pending_${companyId}_${userId}`,

                readPending() {
                    try { return JSON.parse(localStorage.getItem(this.pendingKey)); } catch (e) { return null; }
                },
                savePending(pending) {
                    this.pending = pending;
                    this.pendingUnsure = false;
                    this.pendingMessage = '';
                    try { localStorage.setItem(this.pendingKey, JSON.stringify(pending)); } catch (e) { /* stockage indisponible */ }
                },
                clearPending() {
                    this.pending = null;
                    this.pendingUnsure = false;
                    this.pendingMessage = '';
                    try { localStorage.removeItem(this.pendingKey); } catch (e) { /* stockage indisponible */ }
                },
                newReference() {
                    return Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
                },

                // Envoie l'opération en attente ; en cas de doute, la garde pour la renvoyer à l'identique
                async sendPending() {
                    const pending = this.pending;
                    const data = await this.send(pending.url, pending.payload);
                    if (data.success) {
                        this.clearPending();
                        this.finishOperation(pending, data);
                    } else if (data.unsure || (data.expired && this.pendingUnsure)) {
                        this.playError();
                        this.pendingMessage = data.expired ? this.expiredMessage : (this.pendingUnsure ? 'Toujours pas de réponse. Vérifiez Internet, puis réessayez.' : '');
                        this.pendingUnsure = true;
                    } else {
                        this.clearPending();
                        this.playError();
                        if (data.price_changed) await this.refreshCartPrices();
                        alert(data.expired ? this.expiredMessage : (data.message || 'L\'opération a été refusée.'));
                    }
                },
                // Un prix a changé depuis l'affichage : le panier prend le nouveau
                async refreshCartPrices() {
                    await this.loadProducts();
                    this.cart.forEach(item => {
                        const product = this.products.find(p => p.id === item.id);
                        if (!product) return;
                        item.price = parseFloat(product.selling_price);
                        item.tax = parseFloat(product.tax_specific) || 0;
                    });
                    this.receivedAmount = '';
                },
                async retryPending() {
                    if (this.pendingBusy || !this.pending) return;
                    this.pendingBusy = true;
                    await this.sendPending();
                    this.pendingBusy = false;
                },
                // Avant d'abandonner, on vérifie que le serveur ne l'a pas déjà enregistrée
                async abandonPending() {
                    if (this.pendingBusy || !this.pending) return;
                    this.pendingBusy = true;
                    const pending = this.pending;
                    const data = await this.send(`/api/pos/operations/${pending.payload.reference}`, null, 'GET');
                    this.pendingBusy = false;
                    if (!data.success) {
                        this.pendingMessage = data.expired ? this.expiredMessage : 'Toujours pas de réponse. Attendez le retour d\'Internet avant d\'abandonner.';
                        return;
                    }
                    this.clearPending();
                    if (data.recorded) this.finishOperation(pending, data.recorded);
                    else alert('Rien n\'a été enregistré. Vous pouvez recommencer.');
                },
                finishOperation(pending, data) {
                    return pending.type === 'invoice' ? this.finishInvoice(data) : this.finishSale(pending.payload.items, data);
                },
                
                // Enregistrer la vente
                async processSale() {
                    if (this.processing || this.pending || !this.canValidate) return;

                    this.processing = true;
                    const payload = {
                        reference: this.newReference(),
                        items: this.cart.map(item => ({
                            product_id: item.id,
                            quantity: item.quantity,
                            price: item.price
                        })),
                        payment_method: this.paymentMethod,
                        discount_percent: this.discountBase > 0 ? (this.discountAmount / this.discountBase * 100) : 0,
                        delivery_status: this.deliveryStatus,
                        total: this.cartTotal,
                        customer_id: this.selectedCustomer ? this.selectedCustomer.id : null
                    };
                    // « Partiel » du montant entier = vente payée
                    if (this.payingNow < this.amountDue) payload.amount_paid = this.payingNow;
                    if (this.savingsUsed > 0) payload.savings_amount = this.savingsUsed;
                    if (this.paymentMethod === 'mixed') {
                        payload.payment_details = {
                            cash: this.mixedCash,
                            card: parseFloat(this.mixedCard) || 0,
                            mobile: parseFloat(this.mixedMobile) || 0
                        };
                    }

                    this.savePending({ type: 'sale', url: '/api/pos/sale', amount: this.cartTotal, payload });
                    await this.sendPending();
                    this.processing = false;
                },

                // Fenêtre de fin : ce qui vient de se passer, et ce que le client doit encore
                get lastIsCredit() {
                    return !this.lastIsPayment && this.lastRemaining > 0 && this.lastAmountPaid <= 0;
                },
                get successTitle() {
                    if (this.lastIsPayment) return 'Paiement enregistré';
                    return this.lastIsCredit ? 'Vente à crédit enregistrée' : 'Vente enregistrée';
                },

                // La vente est enregistrée : ticket, puis caisse prête pour le client suivant
                finishSale(soldItems, data) {
                    this.playSuccess();
                    this.lastIsPayment = false;
                    this.lastCustomerName = data.customer_name || null;
                    this.lastSaleAmount = data.total;
                    this.lastSaleDbId = data.sale_id || null;
                    this.lastInvoiceNumber = data.invoice_number || null;
                    this.lastEmcefResult = data.emcef || null;
                    this.lastAmountPaid = data.amount_paid ?? data.total;
                    this.lastRemaining = data.remaining || 0;
                    this.showSuccessModal = true;
                    this.clearCart();
                    this.sessionStats = data.session;

                    // Mise à jour locale immédiate du stock affiché
                    this.updateDisplayedStock(soldItems);

                    // Puis rafraîchir depuis le serveur
                    this.loadProducts();
                },

                // Mise à jour immédiate du stock affiché après vente
                updateDisplayedStock(soldItems) {
                    let updated = [...this.products];
                    for (const sold of soldItems) {
                        const idx = updated.findIndex(p => p.id === sold.product_id);
                        if (idx >= 0) {
                            updated[idx] = {
                                ...updated[idx],
                                quantity: Math.max(0, updated[idx].quantity - sold.quantity)
                            };
                        }
                    }
                    this.products = updated.filter(p => p.quantity > 0);
                },
                
                // ── Encaissement facture ──────────────────
                async searchInvoices() {
                    const q = this.invoiceSearch.trim();
                    // q vide => liste des factures impayées par ordre de création
                    this.invoiceSearching = true;
                    try {
                        const res = await fetch(`/api/pos/invoices/search?q=${encodeURIComponent(q)}`, {
                            headers: this.getHeaders()
                        });
                        this.invoiceResults = await res.json();
                    } catch (e) {
                        console.error('Erreur recherche factures:', e);
                    } finally {
                        this.invoiceSearching = false;
                    }
                },

                selectInvoice(invoice) {
                    this.selectedInvoice = invoice;
                    this.invoiceAmount = invoice.remaining;
                    this.invoicePaymentMethod = 'cash';
                },

                cancelInvoiceSelection() {
                    this.selectedInvoice = null;
                    this.invoiceAmount = '';
                },

                async submitInvoicePayment() {
                    if (!this.selectedInvoice || this.invoiceProcessing || this.pending) return;
                    const amount = parseFloat(this.invoiceAmount) || 0;
                    if (amount <= 0) return;

                    this.invoiceProcessing = true;
                    this.savePending({
                        type: 'invoice',
                        url: `/api/pos/invoices/${this.selectedInvoice.id}/pay`,
                        amount,
                        payload: { reference: this.newReference(), amount, payment_method: this.invoicePaymentMethod }
                    });
                    await this.sendPending();
                    this.invoiceProcessing = false;
                },

                finishInvoice(data) {
                    this.playSuccess();
                    this.lastIsPayment = true;
                    this.lastCustomerName = data.customer_name || null;
                    this.lastSaleAmount = data.collected;
                    this.lastInvoiceNumber = data.invoice_number;
                    this.lastAmountPaid = data.amount_paid;
                    this.lastRemaining = data.remaining;
                    this.lastSaleDbId = data.sale_id;
                    this.lastEmcefResult = null;
                    this.showSuccessModal = true;
                    this.sessionStats = data.session;
                    this.selectedInvoice = null;
                    this.invoiceAmount = '';
                    // Rafraîchir la liste des factures impayées
                    this.searchInvoices();
                },

                // Formater le prix
                formatPrice(amount) {
                    return new Intl.NumberFormat('fr-FR', {
                        style: 'currency',
                        currency: 'XOF',
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 0
                    }).format(Math.round(amount || 0));
                },
                
                // Calculer la différence
                getDifference() {
                    return parseFloat(this.closingAmount || 0) - this.sessionStats.cash_in_drawer;
                },
                
                // Classe CSS pour la différence
                getDifferenceClass() {
                    const diff = this.getDifference();
                    if (Math.abs(diff) < 1) return 'bg-green-100 dark:bg-green-900/30 text-green-700 dark:text-green-400';
                    return 'bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-400';
                },
                
                // Formater la différence
                formatDifference() {
                    const diff = this.getDifference();
                    const formatted = this.formatPrice(Math.abs(diff));
                    if (Math.abs(diff) < 1) return '✓ Correct';
                    return diff > 0 ? `+${formatted} (excédent)` : `-${formatted} (manquant)`;
                },

                // === RAPPORT DE CAISSE ===
                
                // Ouvrir le modal du rapport
                async openReportModal() {
                    this.showReportModal = true;
                    await this.loadReport();
                },

                // Charger les données du rapport
                async loadReport() {
                    this.reportLoading = true;
                    try {
                        const response = await fetch('/api/pos/report', {
                            headers: this.getHeaders()
                        });
                        const data = await response.json();
                        if (data.success) {
                            this.reportData = data;
                        }
                    } catch (error) {
                        console.error('Erreur chargement rapport:', error);
                    } finally {
                        this.reportLoading = false;
                    }
                },

                // Charger l'historique des sessions
                async loadSessionHistory() {
                    try {
                        const response = await fetch('/api/pos/report/history', {
                            headers: this.getHeaders()
                        });
                        this.sessionHistory = await response.json();
                    } catch (error) {
                        console.error('Erreur chargement historique:', error);
                    }
                },

                // Télécharger le PDF
                downloadPdf(sessionId = null) {
                    const id = sessionId || (this.reportData?.session?.id);
                    if (id) {
                        window.open(`/api/pos/report/${id}/pdf`, '_blank');
                    }
                },

                // Télécharger Excel/CSV
                downloadExcel(sessionId = null) {
                    const id = sessionId || (this.reportData?.session?.id);
                    if (id) {
                        window.open(`/api/pos/report/${id}/excel`, '_blank');
                    }
                },

                // Formater une date
                formatDate(dateString) {
                    if (!dateString) return '-';
                    return new Date(dateString).toLocaleString('fr-FR', {
                        day: '2-digit',
                        month: '2-digit',
                        year: 'numeric',
                        hour: '2-digit',
                        minute: '2-digit'
                    });
                },

                // Formater durée
                formatDuration(minutes) {
                    if (!minutes) return '-';
                    const hours = Math.floor(minutes / 60);
                    const mins = minutes % 60;
                    return hours > 0 ? `${hours}h ${mins}min` : `${mins}min`;
                }
            };
        }
    </script>
</x-filament-panels::page>
