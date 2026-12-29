@extends('reports.layout', ['title' => 'Synthèse d\'activité'])

@php
    $money = fn ($v) => \App\Support\Num::money($v, $company->currency);
    $amount = fn ($v) => \App\Support\Num::amount($v);
    $tone = fn ($v) => $v >= 0 ? 'pos' : 'neg';
    $monthNames = ['', 'Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc'];
    $totalPayments = $salesByPayment->sum('total');
    $credit = $summary['tva_to_pay'] < 0;
@endphp

@section('meta')
    @include('reports.partials.period', ['from' => $startDate, 'to' => $endDate])
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Chiffre d\'affaires HT', 'value' => $money($summary['revenue'])],
        ['label' => 'Coût des articles vendus', 'value' => $money($summary['cost']), 'sub' => 'prix d\'achat HT'],
        ['label' => 'Bénéfice brut', 'value' => $money($summary['gross_profit']), 'tone' => $tone($summary['gross_profit']), 'sub' => \App\Support\Num::percent($summary['margin_percent']) . ' du CA'],
        ['label' => 'Dépenses', 'value' => $money($summary['other_expenses'])],
        ['label' => 'Bénéfice après dépenses', 'value' => $money($summary['net_result']), 'tone' => $tone($summary['net_result'])],
    ]])
    @if($summary['missing_cost'])
    <div class="note"><strong>Attention :</strong> certains articles vendus n'ont pas de prix d'achat. Le bénéfice est <strong>surestimé</strong> : le rapport « Rentabilité des ventes » indique lesquels.</div>
    @endif

    <table class="cols"><tr>
        <td class="left">
            <div class="section-title">Ventes</div>
            <table class="data">
                <tr><td>Nombre de ventes</td><td class="text-right">{{ $amount($sales['count']) }}</td></tr>
                @if($sales['credit_notes_count'] > 0)
                <tr><td>Avoirs déduits ({{ $sales['credit_notes_count'] }})</td><td class="text-right neg">−{{ $money($sales['credit_notes_ttc']) }} TTC</td></tr>
                @endif
                <tr><td>Total HT</td><td class="text-right">{{ $money($sales['total_ht']) }}</td></tr>
                <tr><td>TVA collectée</td><td class="text-right">{{ $money($sales['total_tva']) }}</td></tr>
                @if($sales['has_specific'])
                <tr><td>Taxe spécifique</td><td class="text-right">{{ $money($sales['total_specific']) }}</td></tr>
                @endif
                @if($sales['has_aib'])
                <tr><td>AIB retenu</td><td class="text-right">{{ $money($sales['total_aib']) }}</td></tr>
                @endif
                <tr class="total"><td>Total TTC</td><td class="text-right">{{ $money($sales['total_ttc']) }}</td></tr>
            </table>
        </td>
        <td class="right">
            <div class="section-title">Achats</div>
            <table class="data">
                <tr><td>Nombre d'achats</td><td class="text-right">{{ $amount($purchases['count']) }}</td></tr>
                <tr><td>Total HT</td><td class="text-right">{{ $money($purchases['total_ht']) }}</td></tr>
                <tr><td>TVA déductible</td><td class="text-right">{{ $money($purchases['total_tva']) }}</td></tr>
                <tr class="total"><td>Total TTC</td><td class="text-right">{{ $money($purchases['total_ttc']) }}</td></tr>
            </table>
        </td>
    </tr></table>

    <div class="hint">Ventes − achats de la période : {{ $money($summary['sales_minus_purchases']) }} HT. Ce n'est pas votre bénéfice : les articles achetés mais pas encore vendus sont dans le stock.</div>

    <div class="section-title">TVA et stock</div>
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'TVA collectée', 'value' => $money($summary['tva_collected'])],
        ['label' => 'TVA déductible', 'value' => $money($summary['tva_deductible'])],
        ['label' => $credit ? 'Crédit de TVA' : 'TVA à reverser', 'value' => $money(abs($summary['tva_to_pay'])), 'tone' => $credit ? 'pos' : ($summary['tva_to_pay'] > 0 ? 'neg' : null)],
        ['label' => 'Stock au prix d\'achat HT', 'value' => $money($stockValue['achat']), 'sub' => 'stock réel aujourd\'hui'],
        ['label' => 'Stock au prix de vente TTC', 'value' => $money($stockValue['vente']), 'sub' => 'stock réel aujourd\'hui'],
    ]])

    @if(count($months) > 0)
    <div class="section-title">Évolution mensuelle (TTC, en {{ \App\Support\Num::currency($company->currency) }})</div>
    <table class="data">
        <thead><tr>
            <th>Mois</th>
            <th class="text-right">Nb ventes</th>
            <th class="text-right">Ventes</th>
            <th class="text-right">Nb achats</th>
            <th class="text-right">Achats</th>
            <th class="text-right">Dépenses</th>
            <th class="text-right">Solde</th>
        </tr></thead>
        <tbody>
            @foreach($months as $m)
            @php $result = $m['sales_total'] - $m['purchases_total'] - $m['expenses_total']; @endphp
            <tr>
                <td class="bold">{{ $monthNames[(int) $m['month']] ?? $m['month'] }} {{ $m['year'] }}</td>
                <td class="text-right">{{ $amount($m['sales_count']) }}</td>
                <td class="text-right">{{ $amount($m['sales_total']) }}</td>
                <td class="text-right">{{ $amount($m['purchases_count']) }}</td>
                <td class="text-right">{{ $amount($m['purchases_total']) }}</td>
                <td class="text-right">{{ $amount($m['expenses_total']) }}</td>
                <td class="text-right bold">{{ $amount($result) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    <div class="hint">Solde = ventes − achats − dépenses du mois. Il ne tient pas compte du stock, ce n'est pas le bénéfice.</div>
    @endif

    @if($salesByPayment->count() > 0)
    <div class="section-title">Répartition par mode de paiement</div>
    <table class="data">
        <thead><tr>
            <th style="width:40%;">Mode de paiement</th>
            <th style="width:15%;" class="text-right">Nombre</th>
            <th style="width:30%;" class="text-right">Montant TTC</th>
            <th style="width:15%;" class="text-right">Part</th>
        </tr></thead>
        <tbody>
            @foreach($salesByPayment as $payment)
            <tr>
                <td>{{ $payment->label }}</td>
                <td class="text-right">{{ $payment->count }}</td>
                <td class="text-right">{{ $money($payment->total) }}</td>
                <td class="text-right">{{ \App\Support\Num::percent($totalPayments > 0 ? $payment->total / $totalPayments * 100 : 0) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    <table class="cols"><tr>
        @foreach([['Top 10 clients', 'Client', 'Ventes', $topCustomers, 'left'], ['Top 10 fournisseurs', 'Fournisseur', 'Achats', $topSuppliers, 'right']] as [$heading, $who, $what, $people, $side])
        <td class="{{ $side }}">
            @if($people->count() > 0)
            <div class="section-title">{{ $heading }}</div>
            <table class="data">
                <thead><tr><th>{{ $who }}</th><th class="text-right">{{ $what }}</th><th class="text-right">Total TTC</th></tr></thead>
                <tbody>
                    @foreach($people as $person)
                    <tr>
                        <td>{{ $person->name }}</td>
                        <td class="text-right">{{ $person->orders_count }}</td>
                        <td class="text-right">{{ $money($person->total_amount) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
            @endif
        </td>
        @endforeach
    </tr></table>

    <div class="note">Document à usage interne : il ne remplace pas un bilan comptable. Bénéfice brut = ventes HT − prix d'achat HT des articles vendus. Les ventes à crédit sont comptées, même si le client n'a pas encore payé.</div>
@endsection
