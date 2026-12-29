@extends('reports.layout', ['title' => 'Rentabilité des ventes'])

@php
    $money = fn ($v) => \App\Support\Num::money($v, $company->currency);
    $pct = fn ($v) => \App\Support\Num::percent($v);
    $tone = $totals['profit'] >= 0 ? 'pos' : 'neg';
@endphp

@section('meta')
    @include('reports.partials.period', ['from' => $startDate, 'to' => $endDate])
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Ventes', 'value' => \App\Support\Num::amount($totals['sales_count'])],
        ['label' => 'Quantité vendue', 'value' => \App\Support\Num::qty($totals['qty'])],
        ['label' => 'Panier moyen HT', 'value' => $money($totals['avg_basket'])],
        ['label' => 'Remises accordées', 'value' => $money($totals['discount'])],
    ]])
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'CA HT (net de remise)', 'value' => $money($totals['revenue'])],
        ['label' => 'Coût d\'achat HT', 'value' => $money($totals['cost'])],
        ['label' => 'Bénéfice brut', 'value' => $money($totals['profit']), 'tone' => $tone, 'sub' => 'avant les dépenses'],
        ['label' => 'Taux de marge', 'value' => $pct($totals['taux_marge']), 'tone' => $tone, 'sub' => 'bénéfice / coût d\'achat'],
        ['label' => 'Taux de marque', 'value' => $pct($totals['taux_marque']), 'tone' => $tone, 'sub' => 'bénéfice / prix de vente'],
    ]])
    @if($missingCost)
    <div class="note"><strong>Attention :</strong> certains produits n'ont pas de prix d'achat (coût = 0). Le bénéfice est <strong>surestimé</strong> pour ces lignes, marquées d'un « * ». Renseignez leur prix d'achat pour un résultat exact.</div>
    @endif
    <div class="hint">Coût = prix d'achat HT gardé au moment de chaque vente (estimé pour les ventes d'avant la mise à jour de décembre 2026).</div>
@endsection
