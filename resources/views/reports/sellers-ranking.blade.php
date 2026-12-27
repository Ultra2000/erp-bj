@extends('reports.layout', ['title' => 'Classement des vendeurs'])

@php
    $money = fn ($v) => \App\Support\Num::money($v, $currency);
    $amount = fn ($v) => \App\Support\Num::amount($v);
@endphp

@section('meta')
    @include('reports.partials.period', ['from' => $start, 'to' => $end])
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Ventes', 'value' => $amount($total_sales)],
        ['label' => 'Chiffre d\'affaires', 'value' => $money($total_ca)],
        $biggest && $biggest['amount'] > 0 ? ['label' => 'Plus grosse vente', 'value' => $money($biggest['amount']), 'sub' => $biggest['seller'] . ' (' . $biggest['invoice'] . ', ' . $biggest['date'] . ')'] : null,
    ]])

    <table class="data">
        <thead><tr>
            <th style="width:8%;">Rang</th>
            <th style="width:32%;">Vendeur</th>
            <th style="width:12%;" class="text-right">Ventes</th>
            <th style="width:18%;" class="text-right">CA</th>
            <th style="width:16%;" class="text-right">Plus grosse vente</th>
            <th style="width:14%;" class="text-right">Panier moyen</th>
        </tr></thead>
        <tbody>
            @forelse($sellers as $i => $s)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td class="bold">{{ $s['name'] }}</td>
                <td class="text-right">{{ $amount($s['nb']) }}</td>
                <td class="text-right bold">{{ $money($s['ca']) }}</td>
                <td class="text-right">{{ $money($s['max_sale']) }}</td>
                <td class="text-right">{{ $money($s['avg']) }}</td>
            </tr>
            @empty
            <tr><td colspan="6" class="empty">Aucune vente sur cette période.</td></tr>
            @endforelse
            @if(count($sellers))
            <tr class="total"><td colspan="2">TOTAL</td><td class="text-right">{{ $amount($total_sales) }}</td><td class="text-right">{{ $money($total_ca) }}</td><td colspan="2"></td></tr>
            @endif
        </tbody>
    </table>
@endsection
