@extends('reports.layout', ['title' => 'Rapport de caisse'])

@php
    $money = fn ($v) => \App\Support\Num::money($v, $company?->currency);
    $cashRefunded = isset($refunds) ? (float) $refunds->where('payment_method', 'cash')->sum('amount') : 0;
    $share = fn ($v) => \App\Support\Num::percent($session->total_sales > 0 ? $v / $session->total_sales * 100 : 0);
    $methods = ['cash' => 'Espèces', 'card' => 'Carte bancaire', 'mobile' => 'Paiement mobile', 'mixed' => 'Mixte'];
    $short = fn ($method, $other) => ['cash' => 'Espèces', 'card' => 'Carte', 'mobile' => 'Mobile'][$method] ?? $other;
@endphp

@section('meta')
    <div class="doc-line">Session du @dt($session->opened_at, 'd/m/Y')</div>
    <div class="doc-line bold {{ $session->closed_at ? '' : 'pos' }}">{{ $session->closed_at ? 'Session clôturée' : 'Session en cours' }}</div>
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Total des transactions', 'value' => $money($session->total_sales), 'sub' => isset($collections) && $collections->count() > 0 ? 'dont ' . $sales->count() . ' vente(s) et ' . $collections->unique('payable_id')->count() . ' encaissement(s)' : ''],
        ['label' => 'Transactions', 'value' => $session->sales_count],
        $session->sales_count > 0 ? ['label' => 'Panier moyen', 'value' => $money($session->total_sales / $session->sales_count)] : null,
        ['label' => 'Caissier', 'value' => $session->user->name ?? 'N/A'],
    ]])

    <table class="cols"><tr>
        <td class="left">
            <div class="section-title">Session</div>
            <table class="data">
                <tr><td>Ouverture</td><td class="text-right">@dt($session->opened_at, 'd/m/Y H:i')</td></tr>
                <tr><td>Fermeture</td><td class="text-right">{{ $session->closed_at ? \App\Support\DateHelper::fmt($session->closed_at, 'd/m/Y H:i') : 'En cours' }}</td></tr>
                <tr><td>Durée</td><td class="text-right">{{ $session->opened_at->diffForHumans($session->closed_at ?? now(), true) }}</td></tr>
                <tr><td>Nombre de tickets</td><td class="text-right">{{ $session->sales_count }}</td></tr>
            </table>
        </td>
        <td class="right">
            <div class="section-title">Situation de caisse</div>
            <table class="data">
                <tr><td>Fond de caisse</td><td class="text-right">{{ $money($session->opening_amount) }}</td></tr>
                <tr><td>+ Espèces encaissées</td><td class="text-right">{{ $money($session->total_cash - $cashRefunded) }}</td></tr>
                @if($cashRefunded < 0)
                <tr><td>- Rendu aux clients (avoirs)</td><td class="text-right neg">{{ $money($cashRefunded) }}</td></tr>
                @endif
                <tr class="total"><td>= Attendu en caisse</td><td class="text-right">{{ $money($session->expected_amount) }}</td></tr>
                @if($session->closing_amount !== null)
                <tr><td>Montant compté</td><td class="text-right">{{ $money($session->closing_amount) }}</td></tr>
                <tr><td class="bold">Différence</td><td class="text-right bold {{ $session->difference >= 0 ? 'pos' : 'neg' }}">{{ $session->difference >= 0 ? '+' : '' }}{{ $money($session->difference) }}</td></tr>
                @endif
            </table>
        </td>
    </tr></table>

    <div class="section-title">Répartition par mode de paiement</div>
    <table class="data">
        <thead><tr>
            <th style="width:40%;">Mode de paiement</th>
            <th style="width:15%;" class="text-right">Nb tickets</th>
            <th style="width:30%;" class="text-right">Montant</th>
            <th style="width:15%;" class="text-right">Part</th>
        </tr></thead>
        <tbody>
            @foreach($methods as $method => $label)
            @php $stat = $paymentStats->get($method); @endphp
            @continue($method === 'mixed' && ! ($stat->count ?? 0))
            <tr>
                <td>{{ $label }}</td>
                <td class="text-right">{{ $stat->count ?? 0 }}</td>
                <td class="text-right">{{ $money($stat->total ?? 0) }}</td>
                <td class="text-right">{{ $share($stat->total ?? 0) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    @if($topProducts->count() > 0)
    <div class="section-title">Top 10 des produits vendus</div>
    <table class="data">
        <thead><tr><th style="width:55%;">Produit</th><th style="width:15%;" class="text-right">Quantité</th><th style="width:30%;" class="text-right">Montant</th></tr></thead>
        <tbody>
            @foreach($topProducts as $product)
            <tr><td>{{ $product->name }}</td><td class="text-right">{{ \App\Support\Num::qty($product->total_quantity) }}</td><td class="text-right">{{ $money($product->total_amount) }}</td></tr>
            @endforeach
        </tbody>
    </table>
    @endif

    @if($sales->count() > 0)
    <div class="section-title">Liste des ventes ({{ $sales->count() }} tickets{{ $creditedIds->isNotEmpty() ? ', dont ' . $creditedIds->count() . ' annulé(s) par avoir' : '' }})</div>
    <table class="data">
        <thead><tr>
            <th style="width:38%;">N° ticket</th>
            <th style="width:12%;">Heure</th>
            <th style="width:15%;">Mode</th>
            <th style="width:12%;" class="text-right">Articles</th>
            <th style="width:23%;" class="text-right">Total</th>
        </tr></thead>
        <tbody>
            @foreach($sales as $sale)
            <tr>
                <td>{{ $sale->invoice_number }}@if($creditedIds->contains($sale->id)) <em>(annulée par avoir)</em>@endif</td>
                <td>@dt($sale->created_at, 'H:i')</td>
                <td>{{ $short($sale->payment_method, 'Mixte') }}</td>
                <td class="text-right">{{ \App\Support\Num::qty($sale->items->sum('quantity')) }}</td>
                <td class="text-right">{{ $money($sale->total) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    @if(isset($collections) && $collections->count() > 0)
    <div class="section-title">Encaissements de factures ({{ $collections->unique('payable_id')->count() }})</div>
    <table class="data">
        <thead><tr>
            <th style="width:24%;">N° facture</th>
            <th style="width:30%;">Client</th>
            <th style="width:10%;">Heure</th>
            <th style="width:13%;">Mode</th>
            <th style="width:23%;" class="text-right">Montant</th>
        </tr></thead>
        <tbody>
            @foreach($collections as $payment)
            <tr>
                <td>{{ $payment->payable?->invoice_number ?? '-' }}</td>
                <td>{{ $payment->payable?->customer?->name ?? 'Client comptoir' }}</td>
                <td>@dt($payment->created_at, 'H:i')</td>
                <td>{{ $short($payment->payment_method, 'Autre') }}</td>
                <td class="text-right">{{ $money($payment->amount) }}</td>
            </tr>
            @endforeach
            <tr class="total"><td colspan="4">Total encaissements</td><td class="text-right">{{ $money($collections->sum('amount')) }}</td></tr>
        </tbody>
    </table>
    @endif

    @if(isset($refunds) && $refunds->count() > 0)
    <div class="section-title">Remboursements - avoirs ({{ $refunds->unique('payable_id')->count() }})</div>
    <table class="data">
        <thead><tr>
            <th style="width:24%;">N° avoir</th>
            <th style="width:30%;">Client</th>
            <th style="width:10%;">Heure</th>
            <th style="width:13%;">Mode</th>
            <th style="width:23%;" class="text-right">Montant</th>
        </tr></thead>
        <tbody>
            @foreach($refunds as $payment)
            <tr>
                <td>{{ $payment->payable?->invoice_number ?? '-' }}</td>
                <td>{{ $payment->payable?->customer?->name ?? 'Client comptoir' }}</td>
                <td>@dt($payment->created_at, 'H:i')</td>
                <td>{{ \App\Models\Sale::paymentMethodLabel($payment->payment_method) }}</td>
                <td class="text-right">{{ $money($payment->amount) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif
@endsection
