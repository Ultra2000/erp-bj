<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\CaisseController;
use App\Http\Controllers\CashReportController;
use App\Http\Controllers\QuotePdfController;
use App\Http\Controllers\DeliveryNotePdfController;
use App\Http\Controllers\PublicQuoteController;
use App\Http\Middleware\EnsureCompanyAccess;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Routes publiques pour les devis clients
Route::prefix('view/quote')->group(function () {
    Route::get('/{token}', [PublicQuoteController::class, 'show'])->name('public.quote.show');
    Route::post('/{token}/accept', [PublicQuoteController::class, 'accept'])->name('public.quote.accept');
    Route::post('/{token}/reject', [PublicQuoteController::class, 'reject'])->name('public.quote.reject');
});

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// Routes pour les invitations
Route::get('/invitation/{token}', [InvitationController::class, 'show'])->name('invitation.show');
Route::post('/invitation/{token}/accept', [InvitationController::class, 'accept'])->name('invitation.accept');

// Routes API pour la caisse (POS)
Route::middleware(['auth', EnsureCompanyAccess::class])->prefix('api/pos')->group(function () {
    Route::get('/session/check', [CaisseController::class, 'checkSession']);
    Route::post('/session/open', [CaisseController::class, 'openSession']);
    Route::post('/session/close', [CaisseController::class, 'closeSession']);
    Route::get('/products', [CaisseController::class, 'products']);
    Route::get('/products/search', [CaisseController::class, 'searchProducts']);
    Route::get('/products/barcode/{code}', [CaisseController::class, 'productByBarcode']);
    Route::post('/sale', [CaisseController::class, 'recordSale']);
    Route::get('/invoices/search', [CaisseController::class, 'searchInvoices']);
    Route::get('/customers/search', [CaisseController::class, 'searchCustomers']);
    Route::post('/customers', [CaisseController::class, 'storeCustomer']);
    Route::get('/operations/{reference}', [CaisseController::class, 'checkOperation']);
    Route::post('/invoices/{id}/pay', [CaisseController::class, 'payInvoice']);
    
    // Rapports de caisse
    Route::get('/report', [CashReportController::class, 'getSessionReport']);
    Route::get('/report/history', [CashReportController::class, 'getSessionHistory']);
    Route::get('/report/{sessionId}/pdf', [CashReportController::class, 'exportPdf'])->name('pos.report.pdf');
    Route::get('/report/{sessionId}/excel', [CashReportController::class, 'exportExcel'])->name('pos.report.excel');
});

require __DIR__.'/auth.php';

// Route de test pour débugger l'accès admin
Route::get('/test-admin', function () {
    $user = auth()->user();
    if (!$user) {
        return 'Non authentifié';
    }
    
    return [
        'user' => $user->name,
        'email' => $user->email,
        'role' => $user->role,
        'email_verified' => $user->email_verified_at ? 'Oui' : 'Non',
        'guard' => auth()->getDefaultDriver(),
    ];
})->middleware('auth');

// Route pour générer la facture d'un achat (PDF)
use App\Http\Controllers\PurchaseInvoiceController;
use App\Models\Purchase;
use App\Http\Controllers\SaleInvoiceController;
use App\Models\Sale;
use Illuminate\Http\Request;
use App\Http\Controllers\ProductLabelController;

Route::get('/purchases/{purchase}/invoice', [PurchaseInvoiceController::class, 'generate'])
    ->middleware('auth')
    ->name('purchases.invoice');

// IMPORTANT: La route preview doit être AVANT la route invoice pour éviter les conflits
Route::get('/sales/{sale}/invoice/preview', [SaleInvoiceController::class, 'preview'])
    ->middleware('auth')
    ->name('sales.invoice.preview');

Route::get('/sales/{sale}/invoice', [SaleInvoiceController::class, 'generate'])
    ->middleware('auth')
    ->name('sales.invoice');

// Téléchargement des sauvegardes (super admin)
Route::get('/system/backups/download/{file}', [\App\Http\Controllers\BackupController::class, 'download'])
    ->middleware('auth')
    ->name('superadmin.backups.download');

// Reçu de paiement (document interne non fiscal)
Route::get('/payments/{payment}/receipt', function (\App\Models\Payment $payment) {
    // Un paiement fournisseur porte l'identifiant d'un achat, pas d'une vente
    abort_unless($payment->isCustomerPayment(), 404, 'Facture introuvable');

    $sale = \App\Models\Sale::withoutGlobalScopes()->with('customer')->find($payment->payable_id);

    if (!$sale) {
        abort(404, 'Facture introuvable');
    }

    abort_unless(auth()->user()->canAccessCompany($sale->company_id), 403);

    $company = \App\Models\Company::find($sale->company_id);

    $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('payments.receipt', [
        'payment' => $payment,
        'sale' => $sale,
        'company' => $company,
    ]);

    return $pdf->stream("recu-paiement-{$payment->id}.pdf");
})->middleware('auth')->name('payments.receipt');

// Prévisualisation (HTML) avant téléchargement PDF
Route::get('/purchases/{purchase}/invoice/preview', [PurchaseInvoiceController::class, 'preview'])
    ->middleware('auth')
    ->name('purchases.invoice.preview');

// Routes pour les devis (PDF)
Route::get('/quotes/{quote}/pdf', [QuotePdfController::class, 'download'])
    ->middleware('auth')
    ->name('quotes.pdf');

Route::get('/quotes/{quote}/pdf/preview', [QuotePdfController::class, 'stream'])
    ->middleware('auth')
    ->name('quotes.pdf.preview');

// Routes pour les bons de livraison (PDF)
Route::get('/delivery-notes/{deliveryNote}/pdf', [DeliveryNotePdfController::class, 'download'])
    ->middleware('auth')
    ->name('delivery-notes.pdf');

Route::get('/delivery-notes/{deliveryNote}/pdf/preview', [DeliveryNotePdfController::class, 'stream'])
    ->middleware('auth')
    ->name('delivery-notes.pdf.preview');

// API légère pour la caisse (panel caisse ou admin) - protégée auth
// OPTIMISÉ: Sélection uniquement des champs nécessaires + index utilisés
Route::middleware('auth')->group(function () {
    Route::get('/admin/api/products', function (\Illuminate\Http\Request $request) {
        $q = $request->query('q');
        if(!$q){ return []; }
        
        // Optimisation: Utiliser select explicite et limit strict
        return \App\Models\Product::query()
            ->select(['id', 'name', 'code', 'price', 'stock', 'min_stock']) // Sélection explicite
            ->whereIn('company_id', $request->user()->companies()->select('companies.id'))
            ->where(function($w) use ($q){
                $w->where('name', 'like', "%$q%")
                  ->orWhere('code', 'like', "%$q%");
            })
            ->orderBy('name')
            ->limit(20) // Limite réduite pour performance
            ->get();
    });

    Route::post('/admin/api/cash-sale', function (\Illuminate\Http\Request $request) {
        $user = $request->user();
        if(!in_array($user->role, ['admin','cashier'])){
            return response()->json(['success'=>false,'message'=>'Non autorisé'], 403);
        }
        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'tax_percent' => 'nullable|numeric|min:0|max:100',
        ]);
        try {
            $page = new \App\Filament\Pages\Cashier\CashRegisterPage();
            $saleId = $page->recordSale([
                'customer_id' => null,
                'items' => $data['items'],
                'discount_percent' => $data['discount_percent'] ?? 0,
                'tax_percent' => $data['tax_percent'] ?? 0,
            ]);
            return ['success'=>true,'sale_id'=>$saleId];
        } catch (\Throwable $e) {
            return ['success'=>false,'message'=>$e->getMessage()];
        }
    });

    // Recherche directe par code barre / code produit (pour scan)
    // OPTIMISÉ: Utilise l'index sur code + sélection minimale
    Route::get('/admin/api/product-code/{code}', function (string $code) {
        $product = \App\Models\Product::query()
            ->select(['id', 'name', 'code', 'price', 'stock', 'min_stock'])
            ->whereIn('company_id', auth()->user()->companies()->select('companies.id'))
            ->where('code', $code)
            ->first();
            
        if(!$product){
            return response()->json(['success'=>false,'message'=>'Produit introuvable'], 404);
        }
        return [
            'success' => true,
            'data' => $product->toArray()
        ];
    });

    // Impression étiquettes produits (ids=1,2,3 & q=1:3,2:5 pour quantités)
    Route::get('/admin/products/labels/print', [ProductLabelController::class, 'print'])
        ->name('products.labels.print');
});

// Ticket de caisse (impression thermique 80mm)
Route::get('/sales/{saleId}/receipt', function (int $saleId) {
    $sale = Sale::withoutGlobalScopes()->with(['items.product', 'customer', 'cashSession.user', 'payments'])->findOrFail($saleId);
    abort_unless(auth()->user()->canAccessCompany($sale->company_id), 403);
    $company = \App\Models\Company::find($sale->company_id);

    return view('prints.receipt', [
        'sale' => $sale,
        'company' => $company,
    ]);
})->middleware('auth')->name('sales.receipt');

// Reçu de mouvement d'épargne / tontine (ticket thermique 80mm)
Route::get('/savings/{txId}/receipt', function (int $txId) {
    $tx = \App\Models\SavingsTransaction::withoutGlobalScopes()
        ->with(['customer', 'createdBy'])
        ->findOrFail($txId);

    $user = auth()->user();
    if (! $user->is_super_admin && ! $user->companies()->where('companies.id', $tx->company_id)->exists()) {
        abort(403);
    }

    $company = \App\Models\Company::find($tx->company_id);

    return view('prints.savings-receipt', [
        'tx' => $tx,
        'company' => $company,
    ]);
})->middleware('auth')->name('savings.receipt');

// Routes publiques signées pour vérification d'authenticité d'une facture
Route::get('/verify/purchase/{purchase}', function (Request $request, Purchase $purchase) {
    if (! $request->hasValidSignature()) {
        abort(401, 'Lien de vérification invalide ou expiré');
    }
    $expectedCode = substr(sha1($purchase->id . '|' . $purchase->invoice_number . '|' . ($purchase->total ?? $purchase->items->sum('total_price')) . '|' . $purchase->created_at), 0, 12);
    return view('verify.invoice', [
        'type' => 'purchase',
        'model' => $purchase->load(['items.product', 'supplier']),
        'computedCode' => $expectedCode,
        'invoiceNumber' => $purchase->invoice_number,
        'amount' => $purchase->total ?? $purchase->items->sum('total_price'),
        'date' => $purchase->created_at,
    ]);
})->name('purchases.invoice.verify');

Route::get('/verify/sale/{sale}', function (Request $request, Sale $sale) {
    if (! $request->hasValidSignature()) {
        abort(401, 'Lien de vérification invalide ou expiré');
    }
    $expectedCode = substr(sha1($sale->id . '|' . $sale->invoice_number . '|' . ($sale->total ?? $sale->items->sum('total_price')) . '|' . $sale->created_at), 0, 12);
    return view('verify.invoice', [
        'type' => 'sale',
        'model' => $sale->load(['items.product', 'customer']),
        'computedCode' => $expectedCode,
        'invoiceNumber' => $sale->invoice_number,
        'amount' => $sale->total ?? $sale->items->sum('total_price'),
        'date' => $sale->created_at,
    ]);
})->name('sales.invoice.verify');

// Routes Multi-Entrepôts (impression)
Route::middleware('auth')->group(function () {
    Route::get('/stock-transfers/{transfer}/print', function (int $transfer) {
        $transfer = \App\Models\StockTransfer::withoutGlobalScopes()->findOrFail($transfer);
        abort_unless($transfer->allows(auth()->user(), 'view'), 403);
        return view('prints.stock-transfer', ['transfer' => $transfer->load(['sourceWarehouse', 'destinationWarehouse', 'items.product', 'requestedBy', 'approvedBy'])]);
    })->name('stock-transfers.print');

    Route::get('/inventories/{inventory}/print', function (int $inventory) {
        $inventory = \App\Models\Inventory::withoutGlobalScopes()->findOrFail($inventory);
        abort_unless($inventory->canBeOpenedBy(auth()->user()), 403);
        return view('prints.inventory', ['inventory' => $inventory->load(['warehouse', 'items.product', 'createdByUser', 'validatedByUser'])]);
    })->name('inventories.print');
});

// Routes pour les rapports PDF
use App\Http\Controllers\StockReportController;
use App\Http\Controllers\AccountingReportController;
use App\Http\Controllers\ReceivablesReportController;

Route::middleware(['auth', EnsureCompanyAccess::class])->prefix('reports')->group(function () {
    // Le droit exigé par famille est défini dans App\Support\Reports

    // Finance : droit « Voir les rapports »
    Route::middleware(EnsureCompanyAccess::class . ':finance')->group(function () {
        Route::get('/receivables/pdf', [ReceivablesReportController::class, 'pdf'])->name('reports.receivables.pdf');
        Route::get('/receivables/excel', [ReceivablesReportController::class, 'excel'])->name('reports.receivables.excel');
        Route::get('/financial/{companyId?}', [AccountingReportController::class, 'financialReport'])->name('reports.financial');
        Route::get('/financial-preview/{companyId?}', [AccountingReportController::class, 'financialReportPreview'])->name('reports.financial.preview');
        Route::get('/sales-journal/{companyId?}', [AccountingReportController::class, 'salesJournal'])->name('reports.sales-journal');
        Route::get('/purchases-journal/{companyId?}', [AccountingReportController::class, 'purchasesJournal'])->name('reports.purchases-journal');
        Route::get('/vat-report/{companyId?}', [AccountingReportController::class, 'vatReport'])->name('reports.vat-report');
        Route::get('/sales-profit/{companyId?}', [AccountingReportController::class, 'profitReport'])->name('reports.profit');
        Route::get('/sellers-ranking/{companyId?}', [AccountingReportController::class, 'sellersRanking'])->name('reports.sellers');
        Route::get('/customers-ranking/{companyId?}', [AccountingReportController::class, 'customersRanking'])->name('reports.customers');
    });

    // Stock : droit « Voir les rapports » ou « Voir les produits »
    Route::middleware(EnsureCompanyAccess::class . ':stock')->group(function () {
        Route::get('/stock-status/{companyId?}', [StockReportController::class, 'stockStatus'])->name('reports.stock-status');
        Route::get('/stock-status-preview/{companyId?}', [StockReportController::class, 'stockStatusPreview'])->name('reports.stock-status.preview');
        Route::get('/stock-movements/{companyId?}', [StockReportController::class, 'stockMovements'])->name('reports.stock-movements');
        Route::get('/inventory-export/{companyId?}', [StockReportController::class, 'exportInventory'])->name('reports.inventory-export');
    });

    // Tontine : rôles qui gèrent la tontine
    Route::middleware(EnsureCompanyAccess::class . ':tontine')->group(function () {
        Route::get('/tontine-overview/{company?}', [\App\Http\Controllers\TontineReportController::class, 'export'])->name('tontine.export');
        Route::get('/tontine-movements/{company?}', [\App\Http\Controllers\TontineReportController::class, 'movements'])->name('reports.savings-movements');
        Route::get('/tontine-summary/{company?}', [\App\Http\Controllers\TontineReportController::class, 'summary'])->name('reports.tontine-summary');
    });

    // Dépenses : droit « Voir » ou « Gérer les dépenses »
    Route::middleware(EnsureCompanyAccess::class . ':depenses')->group(function () {
        Route::get('/expenses/{company?}', [\App\Http\Controllers\ExpenseReportController::class, 'export'])->name('reports.expenses');
    });

    // Relevé d'un client : contrôlé dans le contrôleur (zones de l'agent)
    Route::get('/tontine-statement/{customer}', [\App\Http\Controllers\TontineReportController::class, 'statement'])->name('tontine.statement');
});
