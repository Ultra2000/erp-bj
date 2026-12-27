@extends('reports.layout', ['title' => 'Rapport e-MCeF'])

@php
    $money = fn ($v) => \App\Support\Num::money($v, $company->currency);
    $rate = fn ($v) => \App\Support\Num::qty($v) . ' %';
    $credit = $stats['vat_due'] < 0;
    // Le TTC contient aussi la taxe spécifique, qui n'est ni dans le HT ni dans la TVA
    $specific = round($stats['net_ttc'] - $stats['net_ht'] - $stats['net_vat']);
@endphp

@section('meta')
    <div class="doc-line">DGI Bénin : factures certifiées</div>
    <div class="doc-line bold">{{ $monthName }} {{ $year }}</div>
@endsection

@section('content')
    <table class="data">
        <thead><tr>
            <th style="width:32%;">Synthèse du mois</th>
            <th style="width:11%;" class="text-right">Nombre</th>
            <th style="width:19%;" class="text-right">HT</th>
            <th style="width:19%;" class="text-right">TVA</th>
            <th style="width:19%;" class="text-right">TTC</th>
        </tr></thead>
        <tbody>
            <tr>
                <td>Factures certifiées</td>
                <td class="text-right">{{ $stats['total_invoices'] }}</td>
                <td class="text-right">{{ $money($stats['total_ht']) }}</td>
                <td class="text-right">{{ $money($stats['total_vat']) }}</td>
                <td class="text-right">{{ $money($stats['total_ttc']) }}</td>
            </tr>
            <tr>
                <td>Avoirs émis</td>
                <td class="text-right">{{ $stats['total_credit_notes'] }}</td>
                <td class="text-right neg">{{ $money(-$stats['credit_notes_ht']) }}</td>
                <td class="text-right neg">{{ $money(-$stats['credit_notes_vat']) }}</td>
                <td class="text-right neg">{{ $money(-$stats['credit_notes_ttc']) }}</td>
            </tr>
            <tr class="total">
                <td>Ventes nettes</td>
                <td></td>
                <td class="text-right">{{ $money($stats['net_ht']) }}</td>
                <td class="text-right">{{ $money($stats['net_vat']) }}</td>
                <td class="text-right">{{ $money($stats['net_ttc']) }}</td>
            </tr>
            <tr>
                <td>Achats du mois</td>
                <td class="text-right">{{ $stats['total_purchases'] }}</td>
                <td class="text-right">{{ $money($stats['purchases_ht']) }}</td>
                <td class="text-right">{{ $money($stats['purchases_vat']) }}</td>
                <td class="text-right">{{ $money($stats['purchases_ttc']) }}</td>
            </tr>
        </tbody>
    </table>

    @if($specific > 0)
    <div class="hint">Le TTC des ventes comprend {{ $money($specific) }} de taxe spécifique.</div>
    @endif

    <div class="section-title">TVA nette</div>
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'TVA collectée', 'value' => $money($stats['net_vat'])],
        ['label' => 'TVA déductible', 'value' => $money($stats['purchases_vat'])],
        ['label' => $credit ? 'Crédit de TVA' : 'À reverser à la DGI', 'value' => $money(abs($stats['vat_due'])), 'tone' => $credit ? 'pos' : 'neg', 'sub' => $credit ? 'reportable sur le mois suivant' : ''],
    ]])

    @if(! empty($stats['vat_breakdown']))
    <div class="section-title">Ventes par groupe de taxe</div>
    <table class="data">
        <thead><tr>
            <th style="width:20%;">Groupe</th>
            <th style="width:15%;">Taux TVA</th>
            <th style="width:15%;" class="text-right">Factures</th>
            <th style="width:25%;" class="text-right">Base HT</th>
            <th style="width:25%;" class="text-right">TVA</th>
        </tr></thead>
        <tbody>
            @foreach($stats['vat_breakdown'] as $row)
            <tr>
                <td class="bold">{{ $row['vat_category'] ?? 'A' }}</td>
                <td>{{ $rate($row['vat_rate']) }}</td>
                <td class="text-right">{{ $row['invoice_count'] }}</td>
                <td class="text-right">{{ $money($row['base_ht']) }}</td>
                <td class="text-right">{{ $money($row['vat_amount']) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    @if(! empty($stats['vat_deductible_breakdown']))
    <div class="section-title">TVA déductible par taux (achats)</div>
    <table class="data">
        <thead><tr>
            <th style="width:35%;">Taux TVA</th>
            <th style="width:15%;" class="text-right">Achats</th>
            <th style="width:25%;" class="text-right">Base HT</th>
            <th style="width:25%;" class="text-right">TVA déductible</th>
        </tr></thead>
        <tbody>
            @foreach($stats['vat_deductible_breakdown'] as $row)
            <tr>
                <td>{{ $rate($row['vat_rate'] ?? 18) }}</td>
                <td class="text-right">{{ $row['invoice_count'] }}</td>
                <td class="text-right">{{ $money($row['base_ht']) }}</td>
                <td class="text-right">{{ $money($row['vat_amount']) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    @if(! empty($stats['payment_breakdown']))
    <div class="section-title">Répartition par mode de paiement</div>
    <table class="data">
        <thead><tr><th style="width:50%;">Mode</th><th style="width:20%;" class="text-right">Factures</th><th style="width:30%;" class="text-right">Montant TTC</th></tr></thead>
        <tbody>
            @foreach($stats['payment_breakdown'] as $payment)
            <tr>
                <td>{{ \App\Models\Sale::paymentMethodLabel($payment['payment_method']) }}</td>
                <td class="text-right">{{ $payment['count'] }}</td>
                <td class="text-right">{{ $money($payment['total']) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    <div class="section-title">Compteurs e-MCeF</div>
    <table class="data">
        <thead><tr><th style="width:20%;"></th><th style="width:30%;">NIM</th><th style="width:50%;">Code MECeF</th></tr></thead>
        <tbody>
            <tr><td>Première facture</td><td>{{ $stats['first_nim'] ?? '-' }}</td><td>{{ $stats['first_code_mecef'] ?? '-' }}</td></tr>
            <tr><td>Dernière facture</td><td>{{ $stats['last_nim'] ?? '-' }}</td><td>{{ $stats['last_code_mecef'] ?? '-' }}</td></tr>
            @if($stats['counters'])
            <tr><td>Compteurs DGI</td><td colspan="2">{{ $stats['counters'] }}</td></tr>
            @endif
        </tbody>
    </table>

    <div class="hint">Récapitulatif interne : les données officielles sont celles enregistrées sur la plateforme e-MCeF de la DGI.</div>
@endsection
