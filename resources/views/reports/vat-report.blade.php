@extends('reports.layout', ['title' => 'Rapport de TVA'])

@php
    $money = fn ($v) => \App\Support\Num::money($v, $company->currency);
    $rate = fn ($v) => \App\Support\Num::qty($v) . ' %';
    $due = $report['vat_to_pay'] >= 0;
@endphp

@section('meta')
    @include('reports.partials.period', ['from' => $startDate, 'to' => $endDate])
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'TVA collectée', 'value' => $money($report['vat_collected'])],
        ['label' => 'TVA déductible', 'value' => $money($report['vat_deductible'])],
        ['label' => $due ? 'TVA à reverser' : 'Crédit de TVA', 'value' => $money(abs($report['vat_to_pay'])), 'tone' => $due ? 'neg' : 'pos'],
    ]])

    <div class="section-title">TVA collectée (ventes)</div>
    <table class="data">
        <thead><tr>
            <th style="width:20%;">Taux</th>
            <th style="width:20%;">Catégorie</th>
            <th style="width:30%;" class="text-right">Base HT</th>
            <th style="width:30%;" class="text-right">Montant TVA</th>
        </tr></thead>
        <tbody>
            @forelse($collected as $row)
            <tr>
                <td>{{ $rate($row['rate']) }}</td>
                <td>{{ $row['category'] ?? 'S' }}</td>
                <td class="text-right">{{ $money($row['base']) }}</td>
                <td class="text-right">{{ $money($row['amount']) }}</td>
            </tr>
            @empty
            <tr><td colspan="4" class="empty">Aucune vente sur cette période.</td></tr>
            @endforelse
            @if(count($collected))
            <tr class="total">
                <td colspan="2">Total</td>
                <td class="text-right">{{ $money($report['sales_ht']) }}</td>
                <td class="text-right">{{ $money($report['vat_collected']) }}</td>
            </tr>
            @endif
        </tbody>
    </table>

    <div class="section-title">TVA déductible (achats)</div>
    <table class="data">
        <thead><tr>
            <th style="width:40%;">Taux</th>
            <th style="width:30%;" class="text-right">Base HT</th>
            <th style="width:30%;" class="text-right">Montant TVA</th>
        </tr></thead>
        <tbody>
            @forelse($deductible as $row)
            <tr>
                <td>{{ $rate($row['rate']) }}</td>
                <td class="text-right">{{ $money($row['base']) }}</td>
                <td class="text-right">{{ $money($row['amount']) }}</td>
            </tr>
            @empty
            <tr><td colspan="3" class="empty">Aucun achat sur cette période.</td></tr>
            @endforelse
            @if(count($deductible))
            <tr class="total">
                <td>Total</td>
                <td class="text-right">{{ $money($report['purchases_ht']) }}</td>
                <td class="text-right">{{ $money($report['vat_deductible']) }}</td>
            </tr>
            @endif
        </tbody>
    </table>

    <div class="note"><strong>Avertissement :</strong> ce document est fourni à titre indicatif et n'est pas une déclaration fiscale officielle. Faites vérifier les montants par un expert-comptable avant toute déclaration de TVA à la DGI.</div>
@endsection
