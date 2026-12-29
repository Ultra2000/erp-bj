<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Customer;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Warehouse;
use App\Models\Payment;
use App\Support\DateHelper;
use App\Support\SaleRefund;
use Illuminate\Support\Facades\DB;

/**
 * Service centralisé pour toute la logique métier du Point de Vente (POS).
 * 
 * Élimine la double implémentation CaisseController / CashRegisterPage.
 * Implémentation canonique : warehouse-aware, FIFO destock, sale_price_ht.
 */
class PosService
{
    // ──────────────────────────────────────────────
    //  WAREHOUSE RESOLUTION (4-level priority)
    // ──────────────────────────────────────────────

    /**
     * Résout l'entrepôt POS pour un utilisateur donné.
     * Priorité : assigné > POS > défaut > n'importe lequel.
     */
    public function resolveWarehouse(int $companyId, ?int $userId = null): ?Warehouse
    {
        $user = $userId ? \App\Models\User::find($userId) : auth()->user();
        if (!$user) return null;

        // 1. Entrepôt assigné à l'utilisateur
        $userWarehouse = $user->warehouses()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderByPivot('is_default', 'desc')
            ->first();
        if ($userWarehouse) return $userWarehouse;

        // 2. Entrepôt désigné POS
        $posWarehouse = Warehouse::where('company_id', $companyId)
            ->where('is_active', true)
            ->where('is_pos_location', true)
            ->first();
        if ($posWarehouse) return $posWarehouse;

        // 3. Entrepôt par défaut
        $defaultWarehouse = Warehouse::where('company_id', $companyId)
            ->where('is_active', true)
            ->where('is_default', true)
            ->first();
        if ($defaultWarehouse) return $defaultWarehouse;

        // 4. N'importe quel entrepôt actif
        return Warehouse::where('company_id', $companyId)
            ->where('is_active', true)
            ->first();
    }

    // ──────────────────────────────────────────────
    //  SESSION MANAGEMENT
    // ──────────────────────────────────────────────

    /**
     * Récupère la session ouverte pour un utilisateur.
     */
    public function getOpenSession(int $companyId, int $userId): ?CashSession
    {
        return CashSession::where('company_id', $companyId)
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->first();
    }

    /**
     * Vérifie le statut de la session et retourne les statistiques.
     */
    public function checkSession(int $companyId, int $userId): array
    {
        $session = $this->getOpenSession($companyId, $userId);

        if (!$session) {
            return ['open' => false, 'session' => null];
        }

        $session->recalculate();

        return [
            'open' => true,
            'session' => $this->formatSessionStats($session),
        ];
    }

    /**
     * Ouvre une nouvelle session de caisse.
     */
    public function openSession(int $companyId, int $userId, float $openingAmount = 0): array
    {
        $existing = $this->getOpenSession($companyId, $userId);
        if ($existing) {
            return ['success' => false, 'message' => 'Une session est déjà ouverte'];
        }

        // Utilise le modèle CashSession::openSession qui positionne correctement le status
        $session = CashSession::openSession($companyId, $userId, $openingAmount);

        return [
            'success' => true,
            'session' => $this->formatSessionStats($session),
        ];
    }

    /**
     * Ferme la session de caisse.
     * 
     * Implémente la « Clôture Aveugle » : le montant attendu et l'écart
     * ne sont révélés qu'APRÈS que le caissier ait soumis son comptage.
     * Les données de comparaison sont retournées dans blind_count_result.
     */
    public function closeSession(int $companyId, int $userId, float $closingAmount, ?string $notes = null): array
    {
        $session = $this->getOpenSession($companyId, $userId);
        if (!$session) {
            return ['success' => false, 'message' => 'Aucune session ouverte'];
        }

        // Utilise le modèle qui : recalculate() → met à jour status='closed'
        $session->closeSession($closingAmount, $notes);

        return [
            'success' => true,
            'session' => $session,
            'difference' => floatval($session->difference),
            // Résultats de la clôture aveugle — révélés APRÈS soumission
            'blind_count_result' => [
                'opening_amount' => floatval($session->opening_amount),
                'total_sales' => floatval($session->total_sales),
                'sales_count' => intval($session->sales_count),
                'cash_sales' => floatval($session->total_cash),
                'card_sales' => floatval($session->total_card),
                'mobile_sales' => floatval($session->total_mobile),
                'other_sales' => floatval($session->total_other),
                // Part des ventes que les clients doivent encore
                'unpaid_sales' => max(0, round($session->total_sales - $session->total_cash - $session->total_card - $session->total_mobile - $session->total_other)),
                'expected_cash' => floatval($session->expected_amount),
                'counted' => $closingAmount,
                'difference' => floatval($session->difference),
            ],
        ];
    }

    // ──────────────────────────────────────────────
    //  PRODUCT QUERIES (warehouse-aware)
    // ──────────────────────────────────────────────

    /** Colonnes nécessaires pour afficher un produit et calculer son prix en caisse. */
    protected const PRODUCT_COLUMNS = [
        'products.id', 'products.name', 'products.code', 'products.price', 'products.sale_price_ht',
        'products.vat_rate_sale', 'products.prices_include_vat', 'products.tax_specific_amount',
    ];

    /**
     * Liste les produits disponibles pour le POS.
     */
    public function getProducts(int $companyId, ?Warehouse $warehouse = null, int $limit = 1000): array
    {
        return $this->presentProducts(
            $this->productsInStock($companyId, $warehouse)->orderBy('products.name')->limit($limit)->get(),
            $companyId
        );
    }

    /**
     * Recherche de produits par nom ou code.
     */
    public function searchProducts(int $companyId, string $query, ?Warehouse $warehouse = null, int $limit = 100): array
    {
        if (strlen($query) < 1) return [];

        return $this->presentProducts(
            $this->productsInStock($companyId, $warehouse)
                ->where(function ($q) use ($query) {
                    $q->where('products.name', 'like', "%{$query}%")
                      ->orWhere('products.code', 'like', "%{$query}%")
                      ->orWhere('products.barcode', 'like', "%{$query}%");
                })
                ->orderBy('products.name')->limit($limit)->get(),
            $companyId
        );
    }

    /**
     * Recherche un produit par code-barres (même en rupture de stock).
     */
    public function getProductByBarcode(int $companyId, string $code, ?Warehouse $warehouse = null): ?array
    {
        $code = trim($code);

        // Le code-barres du fabricant d'abord, puis le code interne de nos étiquettes
        foreach (['products.barcode', 'products.code'] as $column) {
            $products = $this->productsInStock($companyId, $warehouse, false)->where($column, $code)->limit(1)->get();
            if ($code !== '' && $products->isNotEmpty()) {
                return $this->presentProducts($products, $companyId)[0];
            }
        }

        return null;
    }

    protected function productsInStock(int $companyId, ?Warehouse $warehouse, bool $availableOnly = true)
    {
        $query = Product::select(self::PRODUCT_COLUMNS)->where('products.company_id', $companyId);

        if (! $warehouse) {
            return $query->selectRaw('products.stock as total_quantity')
                ->when($availableOnly, fn ($q) => $q->where('products.stock', '>', 0));
        }

        return $query->selectRaw('COALESCE(SUM(product_warehouse.quantity), 0) as total_quantity')
            ->join('product_warehouse', 'products.id', '=', 'product_warehouse.product_id')
            ->where('product_warehouse.warehouse_id', $warehouse->id)
            ->groupBy(self::PRODUCT_COLUMNS)
            ->when($availableOnly, fn ($q) => $q->havingRaw('COALESCE(SUM(product_warehouse.quantity), 0) > 0'));
    }

    protected function presentProducts(iterable $products, int $companyId): array
    {
        $company = Company::find($companyId);

        return collect($products)->map(fn (Product $product) => [
            'id' => $product->id,
            'name' => $product->name,
            'code' => $product->code,
            // Ce que le client paie, TVA comprise : la caisse et la vente font le même calcul
            'selling_price' => self::unitPrice($product, $company)['selling_price'],
            'tax_specific' => (float) $product->tax_specific_amount,
            'quantity' => $product->total_quantity,
        ])->values()->all();
    }

    /**
     * Prix d'un produit en caisse. Seule définition : ce qui est affiché est ce qui est enregistré.
     *
     * - prix saisi hors taxe : la TVA s'ajoute ;
     * - prix saisi TTC : le client paie exactement ce prix ;
     * - franchise de TVA : le client paie le prix saisi, sans TVA.
     *
     * Avec e-MCeF, le prix TTC reste recalculé depuis le HT entier transmis à la DGI.
     *
     * @return array{unit_price: float, vat_rate: float, selling_price: float, keeps_ttc: bool}
     */
    public static function unitPrice(Product $product, ?Company $company): array
    {
        $franchise = $company && \App\Models\AccountingSetting::isVatFranchise($company->id);
        $entered = (float) $product->price;
        $includesVat = $product->prices_include_vat && $entered > 0;

        $vatRate = $franchise ? 0.0 : (float) ($product->vat_rate_sale ?? 18);
        $unitPrice = $franchise && $includesVat ? $entered : (float) ($product->sale_price_ht ?? $entered);
        $keepsTtc = $includesVat && $vatRate > 0 && ! $company?->emcef_enabled;

        return [
            'unit_price' => $unitPrice,
            'vat_rate' => $vatRate,
            'selling_price' => $keepsTtc ? $entered : round($unitPrice * (1 + $vatRate / 100), 4),
            'keeps_ttc' => $keepsTtc,
        ];
    }

    /**
     * Ligne de vente d'un produit en caisse, prête à enregistrer.
     */
    public static function saleLine(Product $product, float $quantity, ?Company $company): SaleItem
    {
        $price = self::unitPrice($product, $company);
        $ht = $quantity * $price['unit_price'];
        $vat = round($ht * ($price['vat_rate'] / 100), 2);
        $taxSpecific = $product->tax_specific_amount > 0 ? round($product->tax_specific_amount * $quantity, 2) : 0;

        $line = new SaleItem([
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $price['unit_price'],
            'unit_price_ht' => $price['unit_price'],
            'vat_rate' => $price['vat_rate'],
            'vat_category' => $product->vat_category ?? 'S',
            'tax_specific_amount' => $product->tax_specific_amount,
            'tax_specific_label' => $product->tax_specific_label,
            'tax_specific_total' => $taxSpecific,
        ]);

        if ($price['keeps_ttc']) {
            $line->ttcTotal = round($quantity * $price['selling_price']);
            $ht = round($line->ttcTotal / (1 + $price['vat_rate'] / 100));
            $vat = $line->ttcTotal - $ht;
        }

        // Montants exacts pour le total de la vente, arrondi une seule fois à la fin
        $line->exact = ['ht' => $ht, 'vat' => $vat, 'tax_specific' => $taxSpecific];

        return $line;
    }

    // ──────────────────────────────────────────────
    //  SALE RECORDING (canonical implementation)
    // ──────────────────────────────────────────────

    /**
     * Enregistre une vente POS.
     * 
     * Implémentation canonique unique :
     * - Prix calculés par saleLine(), comme à l'écran
     * - Vérifie le stock au niveau entrepôt (warehouse-aware)
     * - Déstockage FIFO via warehouse->deductStockFIFO()
     * - Force les totaux post-observers
     * - Certification e-MCeF hors transaction
     */
    public function recordSale(
        int $companyId,
        CashSession $session,
        array $items,
        string $paymentMethod = 'cash',
        ?array $paymentDetails = null,
        ?int $customerId = null,
        float $discountPercent = 0,
        ?Warehouse $warehouse = null,
        ?float $amountPaid = null,
        string $deliveryStatus = 'delivered',
        ?int $savingsAmount = null,
        ?string $reference = null,
        ?float $displayedTotal = null
    ): array {
        if ($recorded = $this->findRecorded($companyId, $reference)) {
            return $recorded;
        }

        if (empty($items)) {
            return ['success' => false, 'message' => 'Le panier est vide'];
        }

        // Le client vient du navigateur : il doit être de cette entreprise (son épargne peut servir à payer)
        if ($customerId && ! Customer::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($customerId)->exists()) {
            return ['success' => false, 'message' => 'Client introuvable'];
        }

        $discountPercent = max(0, min(100, $discountPercent));

        $company = Company::find($companyId);

        try {
            // ── 1. Pré-calculer les totaux AVANT toute opération ──
            $itemsToCreate = [];
            $totalHt = 0;
            $totalVat = 0;
            $totalTaxSpec = 0;

            foreach ($items as $item) {
                $product = Product::where('company_id', $companyId)->findOrFail($item['product_id']);
                $qty = floatval($item['quantity']);
                if ($qty <= 0) $qty = 1;

                // Vérification du stock au niveau entrepôt
                if ($warehouse) {
                    $stock = DB::table('product_warehouse')
                        ->where('product_id', $product->id)
                        ->where('warehouse_id', $warehouse->id)
                        ->sum('quantity') ?? 0;

                    if ($stock < $qty) {
                        throw new \RuntimeException("Stock insuffisant pour {$product->name}");
                    }
                }

                $line = self::saleLine($product, $qty, $company);
                $totalHt += $line->exact['ht'];
                $totalVat += $line->exact['vat'];
                $totalTaxSpec += $line->exact['tax_specific'];
                $itemsToCreate[] = $line;
            }

            // Appliquer la remise globale sur HT + TVA (la taxe spécifique n'est pas remisée),
            // puis arrondir à l'entier (FCFA, pas de sous-unité)
            $discountMultiplier = 1 - ($discountPercent / 100);
            $discountedHt = $totalHt * $discountMultiplier;
            $discountedVat = $totalVat * $discountMultiplier;
            $totalHt = round($discountedHt);
            $totalVat = round($discountedVat);
            $totalTtc = round(round($discountedHt + $discountedVat + $totalTaxSpec, 2));

            // Le caissier a encaissé ce que l'écran affichait : si un prix a changé entre-temps,
            // enregistrer un autre total créerait un écart de caisse.
            if ($displayedTotal !== null && abs($displayedTotal - $totalTtc) > 1) {
                return [
                    'success' => false,
                    'price_changed' => true,
                    'message' => 'Un prix a changé : la vente fait ' . number_format($totalTtc, 0, ',', ' ') . ' F et non ' . number_format($displayedTotal, 0, ',', ' ') . ' F. Vérifiez le nouveau total avec le client, puis validez.',
                ];
            }

            // ── 2. Créer la vente avec totaux pré-calculés ──
            $sale = DB::transaction(function () use (
                $companyId, $session, $company,
                $paymentMethod, $paymentDetails, $customerId, $discountPercent,
                $itemsToCreate, $totalHt, $totalVat, $totalTtc, $warehouse, $amountPaid, $deliveryStatus, $savingsAmount, $reference
            ) {
                // Client comptoir par défaut
                $resolvedCustomerId = $customerId;
                $isWalkInCustomer = $customerId && Customer::withoutGlobalScopes()->whereKey($customerId)->where('email', 'walkin@pos.local')->exists();
                if (!$resolvedCustomerId) {
                    $walkIn = Customer::withoutGlobalScopes()
                        ->where('company_id', $companyId)
                        ->where('email', 'walkin@pos.local')
                        ->first();

                    if (!$walkIn) {
                        $walkIn = Customer::withoutGlobalScopes()->create([
                            'email' => 'walkin@pos.local',
                            'company_id' => $companyId,
                            'name' => 'Client comptoir',
                            'customer_type' => 'individual',
                            'notes' => 'Client généré automatiquement pour ventes comptoir',
                        ]);
                    } elseif ($walkIn->customer_type !== 'individual') {
                        // Corriger le type si nécessaire (pour les clients comptoir existants)
                        $walkIn->update(['customer_type' => 'individual']);
                    }
                    $resolvedCustomerId = $walkIn->id;
                    $isWalkInCustomer = true;
                }

                // Épargne appliquée (client identifié uniquement, pas le comptoir)
                $savingsApplied = 0;
                $savingsCustomer = null;
                if (! $isWalkInCustomer && $savingsAmount && $savingsAmount > 0 && $resolvedCustomerId) {
                    $savingsCustomer = Customer::withoutGlobalScopes()->find($resolvedCustomerId);
                    if ($savingsCustomer) {
                        $savingsApplied = (int) min($savingsAmount, (int) $savingsCustomer->savings_balance, $totalTtc);
                    }
                }

                // Part réglée par le mode choisi (hors épargne)
                $remainingToPay = max(0, $totalTtc - $savingsApplied);
                $otherPaid = $amountPaid !== null ? max(0, min($amountPaid, $remainingToPay)) : $remainingToPay;
                $effectiveAmountPaid = $savingsApplied + $otherPaid;

                if ($effectiveAmountPaid >= $totalTtc) {
                    $paymentStatus = 'paid';
                } elseif ($effectiveAmountPaid <= 0) {
                    $paymentStatus = 'unpaid';
                } else {
                    $paymentStatus = 'partial';
                }

                // Une dette sans nom ne peut être réclamée à personne
                if ($paymentStatus !== 'paid' && $isWalkInCustomer) {
                    throw new \DomainException('Choisissez le client : sans son nom, on ne saura pas qui doit payer le reste.');
                }

                $paymentDetails = $paymentMethod === 'mixed' ? $this->splitMixedPayment($paymentDetails, $otherPaid) : null;

                $saleData = [
                    'company_id' => $companyId,
                    'customer_id' => $resolvedCustomerId,
                    'warehouse_id' => $warehouse?->id,
                    'cash_session_id' => $session->id,
                    'pos_reference' => $reference,
                    // Rien n'est versé : la vente n'est ni en espèces ni par carte
                    'payment_method' => $effectiveAmountPaid > 0 ? $paymentMethod : 'credit',
                    'payment_details' => $paymentDetails,
                    'payment_status' => $paymentStatus,
                    'amount_paid' => $effectiveAmountPaid,
                    'delivery_status' => $deliveryStatus === 'to_deliver' ? 'to_deliver' : 'delivered',
                    'delivered_at' => $deliveryStatus === 'to_deliver' ? null : now(),
                    'status' => 'completed',
                    'discount_percent' => $discountPercent,
                    'tax_percent' => 0,
                    'total_ht' => $totalHt,
                    'total_vat' => $totalVat,
                    'total' => $totalTtc,
                    'aib_exempt' => $isWalkInCustomer,
                ];

                if ($company?->emcef_enabled) {
                    $saleData['emcef_status'] = 'pending';
                }

                $sale = Sale::create($saleData);

                // Empêcher calculateTotal d'écraser les totaux pré-calculés
                Sale::$skipRecalculationForIds[] = $sale->id;

                try {
                    // Créer les items (le déstockage FIFO est géré par SaleItem::created observer)
                    foreach ($itemsToCreate as $line) {
                        $line->sale_id = $sale->id;
                        $line->save();
                    }
                } finally {
                    Sale::$skipRecalculationForIds = array_diff(
                        Sale::$skipRecalculationForIds, [$sale->id]
                    );
                }

                // Paiement par l'épargne (débite le solde du client + journalise)
                if ($savingsApplied > 0 && $savingsCustomer) {
                    $savingsCustomer->spendSavings($savingsApplied, [
                        'sale_id' => $sale->id,
                        'cash_session_id' => $session->id,
                        'reference' => $sale->invoice_number,
                        'notes' => 'Paiement caisse ' . $sale->invoice_number,
                    ]);
                    Payment::create([
                        'company_id' => $companyId,
                        'payable_type' => Sale::class,
                        'payable_id' => $sale->id,
                        'amount' => $savingsApplied,
                        'payment_method' => 'savings',
                        'payment_date' => DateHelper::now()->toDateString(),
                        'account_number' => '419000',
                        'cash_session_id' => $session->id,
                        'created_by' => auth()->id(),
                    ]);
                }

                // Paiement par le mode choisi (espèces, carte...)
                if ($otherPaid > 0) {
                    Payment::create([
                        'company_id' => $companyId,
                        'payable_type' => Sale::class,
                        'payable_id' => $sale->id,
                        'amount' => $otherPaid,
                        'payment_method' => $paymentMethod,
                        'payment_date' => DateHelper::now()->toDateString(),
                        'account_number' => Payment::ACCOUNTS[$paymentMethod] ?? '530000',
                        'cash_session_id' => $session->id,
                        'created_by' => auth()->id(),
                    ]);
                }

                // Recalculer la session
                $session->recalculate();

                return $sale;
            });

            // ── 3. Certification e-MCeF (hors transaction) ──
            $emcefResult = null;
            if ($company?->emcef_enabled && $sale) {
                try {
                    $emcefService = new EmcefService($company);
                    $emcefResult = $emcefService->submitInvoice($sale);
                    $sale->refresh();
                } catch (\Exception $e) {
                    \Log::error('POS e-MCeF Error', [
                        'sale_id' => $sale->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $sale->refresh();
            $session->refresh();

            return $this->saleResult($sale, $session, $emcefResult);

        } catch (\DomainException $e) {
            // Refus expliqué au caissier : ce n'est pas une panne
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            // La même vente envoyée deux fois en même temps : l'autre envoi l'a enregistrée
            if ($recorded = $this->findRecorded($companyId, $reference)) {
                return $recorded;
            }

            \Log::error('PosService recordSale Error: ' . $e->getMessage(), [
                'company_id' => $companyId,
                'trace' => $e->getTraceAsString(),
            ]);
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Répartition d'un paiement mixte. Les parts carte et mobile sont exactes ;
     * les espèces sont le reste, la monnaie rendue étant déjà déduite.
     *
     * @return array{cash: float, card: float, mobile: float}|null
     */
    protected function splitMixedPayment(?array $details, float $due): ?array
    {
        if ($due <= 0) {
            return null;
        }

        $parts = array_map(fn (string $part) => round((float) ($details[$part] ?? 0)), ['cash' => 'cash', 'card' => 'card', 'mobile' => 'mobile']);

        if (min($parts) < 0 || array_sum($parts) <= 0) {
            throw new \DomainException('Paiement mixte : indiquez la part payée en espèces, par carte et par mobile money.');
        }

        $format = fn (float $amount) => number_format($amount, 0, ',', ' ') . ' F';

        if (array_sum($parts) < $due - 5) {
            throw new \DomainException('Paiement mixte : la répartition fait ' . $format(array_sum($parts)) . ' alors qu\'il faut ' . $format($due) . '.');
        }
        if ($parts['card'] + $parts['mobile'] > $due + 5) {
            throw new \DomainException('Paiement mixte : la carte et le mobile money dépassent ' . $format($due) . '.');
        }

        $parts['card'] = min($parts['card'], $due);
        $parts['mobile'] = min($parts['mobile'], $due - $parts['card']);
        $parts['cash'] = $due - $parts['card'] - $parts['mobile'];

        return $parts;
    }

    /**
     * Retrouve une opération de caisse déjà enregistrée sous cette référence.
     *
     * Quand la connexion coupe, la caisse ne sait pas si son envoi est arrivé :
     * elle le refait avec la même référence et reçoit le premier résultat.
     */
    public function findRecorded(int $companyId, ?string $reference): ?array
    {
        if (! $reference) {
            return null;
        }

        $sale = Sale::withoutGlobalScopes()->where('company_id', $companyId)->where('pos_reference', $reference)->first();
        if ($sale) {
            return $this->saleResult($sale, CashSession::withoutGlobalScopes()->find($sale->cash_session_id));
        }

        $payment = Payment::withoutGlobalScopes()->where('company_id', $companyId)->where('pos_reference', $reference)->first();
        $sale = $payment ? Sale::withoutGlobalScopes()->find($payment->payable_id) : null;

        return $sale ? $this->invoiceResult($sale, CashSession::withoutGlobalScopes()->find($payment->cash_session_id), $payment) : null;
    }

    /** Nom affiché dans la fenêtre de fin ; rien pour un client de passage. */
    protected function customerName(Sale $sale): ?string
    {
        $customer = $sale->customer;

        return $customer && ! in_array($customer->email, Customer::WALK_IN_EMAILS, true) ? $customer->name : null;
    }

    protected function saleResult(Sale $sale, CashSession $session, ?array $emcefResult = null): array
    {
        $emcefResult ??= $sale->emcef_nim ? ['success' => true] : null;

        return [
            'success' => true,
            'sale_id' => $sale->id,
            'invoice_number' => $sale->invoice_number,
            'customer_name' => $this->customerName($sale),
            'total' => $sale->total,
            'amount_paid' => (float) $sale->amount_paid,
            'payment_status' => $sale->payment_status,
            'remaining' => $sale->remaining_amount,
            'emcef' => $emcefResult ? [
                'success' => $emcefResult['success'] ?? false,
                'nim' => $sale->emcef_nim,
                'code' => $sale->emcef_code_mecef,
                'error' => $emcefResult['error'] ?? null,
            ] : null,
            'session' => $this->formatSessionStats($session),
        ];
    }

    protected function invoiceResult(Sale $sale, CashSession $session, Payment $payment): array
    {
        return [
            'success' => true,
            'sale_id' => $sale->id,
            'collected' => (float) $payment->amount,
            'invoice_number' => $sale->invoice_number,
            'customer_name' => $this->customerName($sale),
            'total' => (float) $sale->total,
            'amount_paid' => (float) $sale->amount_paid,
            'payment_status' => $sale->payment_status,
            'remaining' => $sale->remaining_amount,
            'session' => $this->formatSessionStats($session),
        ];
    }

    // ──────────────────────────────────────────────
    //  INVOICE PAYMENT (encaissement facture existante)
    // ──────────────────────────────────────────────

    /**
     * Recherche les factures impayées/partielles par n° facture ou nom client.
     */
    public function searchUnpaidInvoices(int $companyId, string $query, int $limit = 50): array
    {
        $builder = Sale::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'completed')
            ->where(function ($q) {
                $q->whereNull('type')->orWhere('type', '!=', 'credit_note');
            })
            // Exclure les factures annulées par un avoir (plus encaissables).
            // NB : sous-requête brute (sans les global scopes) pour retrouver
            // l'avoir quel que soit le contexte (API caisse, entrepôt...).
            ->where(function ($q) {
                $q->whereNull('payment_status')->orWhere('payment_status', '!=', 'cancelled');
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('sales as cn')
                    ->whereColumn('cn.parent_id', 'sales.id')
                    ->where('cn.type', 'credit_note');
            });

        if (strlen($query) >= 1) {
            // Un numéro peut être enregistré avec ou sans espaces
            $digits = preg_replace('/\D/', '', $query);
            $isPhone = strlen($digits) >= 4 && preg_match('/^[\d\s+().-]+$/', $query);

            // Recherche : par n° de facture, nom ou téléphone du client, impayées en priorité
            $builder
                ->where(function ($q) use ($query, $digits, $isPhone) {
                    $q->where('invoice_number', 'like', "%{$query}%")
                      ->orWhereHas('customer', function ($cq) use ($query, $digits, $isPhone) {
                          $cq->where('name', 'like', "%{$query}%")
                             ->when($isPhone, fn ($w) => $w->orWhereRaw(
                                 "REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '.', '') LIKE ?",
                                 ["%{$digits}%"]
                             ));
                      });
                })
                ->orderByRaw("CASE payment_status WHEN 'unpaid' THEN 1 WHEN 'pending' THEN 2 WHEN 'partial' THEN 3 WHEN 'paid' THEN 4 ELSE 5 END")
                ->orderBy('created_at', 'desc');
        } else {
            // Liste par défaut : factures non soldées, par ordre de création
            $builder
                ->where(function ($q) {
                    $q->whereNull('payment_status')
                      ->orWhere('payment_status', '!=', 'paid');
                })
                ->orderBy('created_at', 'asc');
        }

        return $builder
            ->with('customer:id,name,savings_balance')
            ->limit($limit)
            ->get()
            ->map(fn (Sale $sale) => [
                'id' => $sale->id,
                'invoice_number' => $sale->invoice_number,
                'customer_id' => $sale->customer_id,
                'customer_name' => $sale->customer?->name ?? 'Client comptoir',
                'savings_balance' => (int) ($sale->customer?->savings_balance ?? 0),
                'total' => round((float) $sale->total_with_aib),
                'amount_paid' => round((float) $sale->amount_paid),
                'remaining' => round($sale->remaining_amount),
                'payment_status' => $sale->payment_status,
                'date' => DateHelper::fmt($sale->created_at, 'd/m/Y H:i'),
            ])
            ->toArray();
    }

    /**
     * Encaisse un paiement sur une facture existante.
     */
    public function payInvoice(
        int $companyId,
        CashSession $session,
        int $saleId,
        float $amount,
        string $paymentMethod = 'cash',
        ?array $paymentDetails = null,
        ?string $reference = null
    ): array {
        if ($recorded = $this->findRecorded($companyId, $reference)) {
            return $recorded;
        }

        if ($paymentMethod === 'mixed') {
            return ['success' => false, 'message' => 'Encaissez chaque moyen de paiement séparément.'];
        }

        $sale = Sale::withoutGlobalScopes()
            ->where('id', $saleId)
            ->where('company_id', $companyId)
            ->where('status', 'completed')
            ->first();

        if (!$sale) {
            return ['success' => false, 'message' => 'Facture introuvable'];
        }

        if ($sale->payment_status === 'paid') {
            return ['success' => false, 'message' => 'Cette facture est déjà réglée'];
        }

        if ($sale->payment_status === 'cancelled' || $sale->type === 'credit_note' || $sale->hasCreditNote()) {
            return ['success' => false, 'message' => 'Cette facture est annulée (un avoir a été généré) : aucun paiement ne peut être enregistré.'];
        }

        $remaining = $sale->remaining_amount;
        if ($amount <= 0) {
            return ['success' => false, 'message' => 'Le montant doit être supérieur à 0'];
        }

        $effectiveAmount = min($amount, $remaining);

        // Paiement par l'épargne : nécessite un client identifié avec un solde suffisant.
        $savingsCustomer = null;
        if ($paymentMethod === 'savings') {
            $savingsCustomer = $sale->customer_id
                ? Customer::withoutGlobalScopes()->find($sale->customer_id)
                : null;

            if (!$savingsCustomer) {
                return ['success' => false, 'message' => 'Aucun client identifié sur cette facture : paiement par épargne impossible.'];
            }

            $balance = (int) $savingsCustomer->savings_balance;
            if ($balance <= 0) {
                return ['success' => false, 'message' => 'Ce client n\'a pas de solde d\'épargne disponible.'];
            }

            $effectiveAmount = (int) min($effectiveAmount, $balance);
            if ($effectiveAmount <= 0) {
                return ['success' => false, 'message' => 'Solde d\'épargne insuffisant.'];
            }
        }

        try {
            $payment = DB::transaction(function () use ($sale, $session, $effectiveAmount, $paymentMethod, $paymentDetails, $companyId, $savingsCustomer, $reference) {
                // Verrou : deux caisses n'encaissent pas deux fois la même facture
                $locked = Sale::withoutGlobalScopes()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
                if (! $locked->canReceivePayment() || $effectiveAmount > $locked->remaining_amount) {
                    throw new \RuntimeException('Cette facture vient de changer : cherchez-la à nouveau pour voir le reste à payer.');
                }
                $sale->useFirstPaymentMethod($paymentMethod, $paymentDetails);

                if ($paymentMethod === 'savings' && $savingsCustomer) {
                    // Débite le solde d'épargne du client + journalise la transaction.
                    $savingsCustomer->spendSavings($effectiveAmount, [
                        'sale_id' => $sale->id,
                        'cash_session_id' => $session->id,
                        'reference' => $sale->invoice_number,
                        'notes' => 'Encaissement facture ' . $sale->invoice_number,
                    ]);
                    $payment = Payment::create([
                        'company_id' => $companyId,
                        'pos_reference' => $reference,
                        'payable_type' => Sale::class,
                        'payable_id' => $sale->id,
                        'amount' => $effectiveAmount,
                        'payment_method' => 'savings',
                        'payment_date' => DateHelper::now()->toDateString(),
                        'account_number' => '419000',
                        'cash_session_id' => $session->id,
                        'created_by' => auth()->id(),
                        'notes' => 'Encaissement facture ' . $sale->invoice_number . ' (épargne)',
                    ]);
                } else {
                    $payment = Payment::create([
                        'company_id' => $companyId,
                        'pos_reference' => $reference,
                        'payable_type' => Sale::class,
                        'payable_id' => $sale->id,
                        'amount' => $effectiveAmount,
                        'payment_method' => $paymentMethod,
                        'payment_date' => DateHelper::now()->toDateString(),
                        'account_number' => Payment::ACCOUNTS[$paymentMethod] ?? '530000',
                        'cash_session_id' => $session->id,
                        'created_by' => auth()->id(),
                        'notes' => 'Encaissement facture ' . $sale->invoice_number,
                    ]);
                }

                $sale->updatePaymentStatus();
                $session->recalculate();

                return $payment;
            });

            $sale->refresh();
            $session->refresh();

            return $this->invoiceResult($sale, $session, $payment);

        } catch (\Throwable $e) {
            if ($recorded = $this->findRecorded($companyId, $reference)) {
                return $recorded;
            }

            \Log::error('PosService payInvoice Error: ' . $e->getMessage(), [
                'sale_id' => $saleId,
                'trace' => $e->getTraceAsString(),
            ]);
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    // ──────────────────────────────────────────────
    //  SALE CANCELLATION
    // ──────────────────────────────────────────────

    /**
     * Annule une vente et restaure le stock.
     */
    public function cancelSale(int $companyId, int $saleId): array
    {
        $sale = Sale::where('id', $saleId)
            ->where('company_id', $companyId)
            ->with('items')
            ->first();

        if (!$sale) {
            return ['success' => false, 'message' => 'Vente introuvable'];
        }

        if ($sale->status === 'cancelled') {
            return ['success' => false, 'message' => 'Vente déjà annulée'];
        }

        if (SaleRefund::alreadyRefunded($sale)) {
            return ['success' => false, 'message' => 'Un avoir a déjà remboursé cette vente : elle ne peut plus être annulée.'];
        }

        DB::transaction(function () use ($sale) {
            $warehouse = $sale->warehouse ?? Warehouse::getDefault($sale->company_id);

            foreach ($sale->items as $item) {
                if ($warehouse) {
                    $warehouse->addStockBack(
                        $item->product_id,
                        $item->quantity,
                        'cancellation',
                        "Annulation vente " . $sale->invoice_number
                    );
                }

                $product = Product::find($item->product_id);
                if ($product) {
                    $product->increment('stock', $item->quantity);
                    $product->clearStockCache();
                }
            }
            $sale->update(['status' => 'cancelled']);
        });

        $restored = SaleRefund::afterCancellation($sale);

        return ['success' => true, 'savings_restored' => $restored];
    }

    // ──────────────────────────────────────────────
    //  HELPERS
    // ──────────────────────────────────────────────

    /**
     * Formate les statistiques de session pour les réponses API.
     */
    public function formatSessionStats(CashSession $session): array
    {
        $collections = $session->getCollectionPayments();
        $hidden = $session->amountsHiddenFrom(auth()->user());

        return [
            'id' => $session->id,
            'opening_amount' => floatval($session->opening_amount),
            // Clôture aveugle : montants absents tant que la caisse n'est pas comptée
            'amounts_hidden' => $hidden,
            'total_sales' => $hidden ? null : floatval($session->total_sales),
            'sales_count' => intval($session->sales_count ?? 0),
            'cash_sales' => $hidden ? null : floatval($session->total_cash),
            'card_sales' => $hidden ? null : floatval($session->total_card),
            'mobile_sales' => $hidden ? null : floatval($session->total_mobile),
            'cash_in_drawer' => $hidden ? null : floatval($session->opening_amount) + floatval($session->total_cash),
            'opened_at' => DateHelper::fmt($session->opened_at, 'H:i'),
            'collections_count' => $collections->unique('payable_id')->count(),
            'collections_total' => $hidden ? null : round($collections->sum('amount')),
        ];
    }
}
