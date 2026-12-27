@extends('reports.layout', ['title' => 'État des stocks'])

@php $money = fn ($v) => \App\Support\Num::money($v, $company->currency); @endphp

@section('meta')
    <div class="doc-line">{{ $warehouse ? 'Entrepôt : ' . $warehouse->name : 'Tous les entrepôts' }}</div>
    @if($lowStockOnly)<div class="doc-line">Stock bas et ruptures uniquement</div>@endif
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Produits', 'value' => \App\Support\Num::amount($stats['total_products'])],
        ['label' => 'Valeur au prix d\'achat HT', 'value' => $money($stats['total_value'])],
        ['label' => 'Valeur au prix de vente TTC', 'value' => $money($stats['total_sell_value'])],
        ['label' => 'Stock bas', 'value' => $stats['low_stock_count'], 'tone' => $stats['low_stock_count'] ? 'warn' : ''],
        ['label' => 'Rupture', 'value' => $stats['out_of_stock_count'], 'tone' => $stats['out_of_stock_count'] ? 'neg' : ''],
    ]])
@endsection
