<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\PosService;
use Illuminate\Http\Request;
use Filament\Facades\Filament;

/**
 * Contrôleur REST pour le Point de Vente.
 * 
 * Rôle : extraction des données HTTP uniquement.
 * Toute la logique métier est déléguée à PosService.
 */
class CaisseController extends Controller
{
    public function __construct(
        protected PosService $posService
    ) {}

    /**
     * Résout le company_id depuis le contexte HTTP (tenant, header, session, user).
     */
    protected function getCompanyId(Request $request): ?int
    {
        $tenant = Filament::getTenant();
        if ($tenant) return $tenant->id;

        if ($request->hasHeader('X-Company-Id')) {
            return (int) $request->header('X-Company-Id');
        }

        if (session()->has('filament_tenant_id')) {
            return (int) session('filament_tenant_id');
        }

        $user = auth()->user();
        if ($user && method_exists($user, 'companies')) {
            return $user->companies()->first()?->id;
        }
        if ($user && isset($user->company_id)) {
            return $user->company_id;
        }

        return null;
    }

    protected function resolveCompany(Request $request): ?Company
    {
        $tenant = Filament::getTenant();
        if ($tenant) return $tenant;

        $companyId = $this->getCompanyId($request);
        return $companyId ? Company::find($companyId) : null;
    }

    protected function userCan(Request $request, string $permission): bool
    {
        $user = auth()->user();
        if (!$user || !method_exists($user, 'hasPermission')) return false;

        return $user->hasPermission($permission, $this->resolveCompany($request));
    }

    // ── Session ─────────────────────────────────

    public function checkSession(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        if (!$companyId) {
            return response()->json(['open' => false, 'session' => null]);
        }

        return response()->json(
            $this->posService->checkSession($companyId, auth()->id())
        );
    }

    public function openSession(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        if (!$companyId) {
            return response()->json(['success' => false, 'message' => 'Aucune entreprise sélectionnée'], 400);
        }

        $result = $this->posService->openSession(
            $companyId,
            auth()->id(),
            floatval($request->input('opening_amount', 0))
        );

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    public function closeSession(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        if (!$companyId) {
            return response()->json(['success' => false, 'message' => 'Aucune entreprise sélectionnée'], 400);
        }

        $result = $this->posService->closeSession(
            $companyId,
            auth()->id(),
            floatval($request->input('closing_amount', 0)),
            $request->input('notes')
        );

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    // ── Products ────────────────────────────────

    public function products(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        if (!$companyId) return response()->json([]);

        $warehouse = $this->posService->resolveWarehouse($companyId, auth()->id());

        return response()->json(
            $this->posService->getProducts($companyId, $warehouse)
        )->header('Cache-Control', 'no-store');
    }

    public function searchProducts(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        $query = $request->query('q', '');

        if (!$companyId || strlen($query) < 1) return response()->json([]);

        $warehouse = $this->posService->resolveWarehouse($companyId, auth()->id());

        return response()->json(
            $this->posService->searchProducts($companyId, $query, $warehouse)
        )->header('Cache-Control', 'no-store');
    }

    public function productByBarcode(Request $request, string $code)
    {
        $companyId = $this->getCompanyId($request);
        if (!$companyId) return response()->json(['error' => 'No company'], 400);

        $warehouse = $this->posService->resolveWarehouse($companyId, auth()->id());
        $product = $this->posService->getProductByBarcode($companyId, $code, $warehouse);

        if (!$product) {
            return response()->json(['error' => 'Product not found'], 404);
        }

        return response()->json($product);
    }

    // ── Invoices (encaissement) ────────────────

    public function searchInvoices(Request $request)
    {
        if (!$this->userCan($request, 'pos.collect')) {
            return response()->json(['success' => false, 'message' => 'Permission refusée'], 403);
        }

        $companyId = $this->getCompanyId($request);
        $query = $request->query('q', '');

        if (!$companyId) return response()->json([]);

        return response()->json(
            $this->posService->searchUnpaidInvoices($companyId, $query)
        );
    }

    /**
     * Recherche de clients identifiés (pour le POS) avec leur solde d'épargne.
     */
    public function searchCustomers(Request $request)
    {
        if (!$this->userCan($request, 'pos.sell')) {
            return response()->json(['success' => false, 'message' => 'Permission refusée'], 403);
        }

        $companyId = $this->getCompanyId($request);
        if (!$companyId) return response()->json([]);

        $query = trim((string) $request->query('q', ''));

        $customers = \App\Models\Customer::withoutGlobalScopes()
            ->where('company_id', $companyId)
            // Un client sans e-mail (tous ceux ajoutés à la caisse) doit rester trouvable
            ->where(fn ($q) => $q->whereNull('email')->orWhereNotIn('email', \App\Models\Customer::WALK_IN_EMAILS))
            ->where('name', '!=', 'Client comptoir')
            ->when($query !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$query}%")
                ->orWhere('phone', 'like', "%{$query}%")))
            ->orderBy('name')
            ->limit(30)
            ->get(['id', 'name', 'phone', 'savings_balance'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'savings_balance' => (int) $c->savings_balance,
            ]);

        return response()->json($customers);
    }

    /**
     * Ajoute un client depuis la caisse (vente à crédit ou partielle d'un nouveau client).
     */
    public function storeCustomer(Request $request)
    {
        if (!$this->userCan($request, 'pos.sell') || !$this->userCan($request, 'customers.create')) {
            return response()->json(['success' => false, 'message' => 'Votre rôle ne permet pas de créer un client.'], 403);
        }

        $companyId = $this->getCompanyId($request);
        $name = trim((string) $request->input('name'));
        $phone = trim((string) $request->input('phone')) ?: null;

        if ($name === '' || mb_strtolower($name) === 'client comptoir') {
            return response()->json(['success' => false, 'message' => 'Écrivez le nom du client.'], 422);
        }

        $customers = \App\Models\Customer::withoutGlobalScopes();
        if ($phone && $known = (clone $customers)->where('company_id', $companyId)->where('phone', $phone)->first()) {
            return response()->json(['success' => false, 'message' => "Ce numéro est déjà celui de {$known->name} : cherchez ce client."], 422);
        }

        $customer = $customers->create([
            'company_id' => $companyId,
            'name' => mb_substr($name, 0, 255),
            'phone' => $phone ? mb_substr($phone, 0, 50) : null,
            'customer_type' => 'individual',
        ]);

        return response()->json(['success' => true, 'customer' => [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'savings_balance' => 0,
        ]]);
    }

    /**
     * Une opération envoyée juste avant une coupure a-t-elle été enregistrée ?
     */
    public function checkOperation(Request $request, string $reference)
    {
        if (!$this->userCan($request, 'pos.sell') && !$this->userCan($request, 'pos.collect')) {
            return response()->json(['success' => false, 'message' => 'Permission refusée'], 403);
        }

        $companyId = $this->getCompanyId($request);

        return response()->json([
            'success' => true,
            'recorded' => $companyId ? $this->posService->findRecorded($companyId, $reference) : null,
        ]);
    }

    /** Référence donnée par la caisse à l'opération, pour ne jamais la compter deux fois. */
    protected function reference(Request $request): ?string
    {
        $reference = $request->input('reference');

        return is_string($reference) && preg_match('/^[\w-]{16,64}$/', $reference) ? $reference : null;
    }

    public function payInvoice(Request $request, int $id)
    {
        if (!$this->userCan($request, 'pos.collect')) {
            return response()->json(['success' => false, 'message' => 'Permission refusée'], 403);
        }

        $companyId = $this->getCompanyId($request);
        if (!$companyId) {
            return response()->json(['success' => false, 'message' => 'Aucune entreprise sélectionnée'], 400);
        }

        if ($recorded = $this->posService->findRecorded($companyId, $this->reference($request))) {
            return response()->json($recorded);
        }

        $session = $this->posService->getOpenSession($companyId, auth()->id());
        if (!$session) {
            return response()->json(['success' => false, 'message' => 'Veuillez ouvrir une session de caisse'], 400);
        }

        $result = $this->posService->payInvoice(
            companyId: $companyId,
            session: $session,
            saleId: $id,
            amount: floatval($request->input('amount', 0)),
            paymentMethod: $request->input('payment_method', 'cash'),
            paymentDetails: $request->input('payment_details'),
            reference: $this->reference($request)
        );

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    // ── Sale ────────────────────────────────────

    public function recordSale(Request $request)
    {
        if (!$this->userCan($request, 'pos.sell')) {
            return response()->json(['success' => false, 'message' => 'Permission refusée'], 403);
        }

        $companyId = $this->getCompanyId($request);
        if (!$companyId) {
            return response()->json(['success' => false, 'message' => 'Aucune entreprise sélectionnée'], 400);
        }

        if ($recorded = $this->posService->findRecorded($companyId, $this->reference($request))) {
            return response()->json($recorded);
        }

        $session = $this->posService->getOpenSession($companyId, auth()->id());
        if (!$session) {
            return response()->json(['success' => false, 'message' => 'Veuillez ouvrir une session de caisse'], 400);
        }

        $items = $request->input('items', []);
        if (empty($items)) {
            return response()->json(['success' => false, 'message' => 'Le panier est vide'], 400);
        }

        $warehouse = $this->posService->resolveWarehouse($companyId, auth()->id());

        $result = $this->posService->recordSale(
            companyId: $companyId,
            session: $session,
            items: $items,
            paymentMethod: $request->input('payment_method', 'cash'),
            paymentDetails: $request->input('payment_details'),
            customerId: $request->input('customer_id'),
            discountPercent: floatval($request->input('discount_percent', 0)),
            warehouse: $warehouse,
            amountPaid: $request->has('amount_paid') ? floatval($request->input('amount_paid')) : null,
            deliveryStatus: $request->input('delivery_status') === 'to_deliver' ? 'to_deliver' : 'delivered',
            savingsAmount: $request->filled('savings_amount') ? (int) $request->input('savings_amount') : null,
            reference: $this->reference($request),
            displayedTotal: is_numeric($request->input('total')) ? (float) $request->input('total') : null
        );

        return response()->json($result, $result['success'] ? 200 : 422);
    }
}
