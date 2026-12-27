@extends('reports.layout', ['title' => 'Classement des clients'])

@php
    $money = fn ($v) => \App\Support\Num::money($v, $currency);
    $amount = fn ($v) => \App\Support\Num::amount($v);
@endphp

@section('meta')
    @include('reports.partials.period', ['from' => $start, 'to' => $end])
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Clients', 'value' => $amount($clients_count)],
        ['label' => 'Ventes', 'value' => $amount($total_sales)],
        ['label' => 'Chiffre d\'affaires', 'value' => $money($total_ca)],
        $biggest && $biggest['amount'] > 0 ? ['label' => 'Plus gros achat', 'value' => $money($biggest['amount']), 'sub' => $biggest['client'] . ' (' . $biggest['invoice'] . ', ' . $biggest['date'] . ')'] : null,
    ]])

    <table class="data">
        <thead><tr>
            <th style="width:7%;">Rang</th>
            <th style="width:28%;">Client</th>
            <th style="width:9%;" class="text-right">Achats</th>
            <th style="width:16%;" class="text-right">CA</th>
            <th style="width:15%;" class="text-right">Plus gros achat</th>
            <th style="width:13%;" class="text-right">Panier moyen</th>
            <th style="width:12%;" class="text-right">Dernier</th>
        </tr></thead>
        <tbody>
            @forelse($customers as $i => $c)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td class="bold">{{ $c['name'] }}@if($c['phone'])<div class="sub" style="font-weight:normal;">{{ $c['phone'] }}</div>@endif</td>
                <td class="text-right">{{ $amount($c['nb']) }}</td>
                <td class="text-right bold">{{ $money($c['ca']) }}</td>
                <td class="text-right">{{ $money($c['max_sale']) }}</td>
                <td class="text-right">{{ $money($c['avg']) }}</td>
                <td class="text-right">{{ $c['last_at'] }}</td>
            </tr>
            @empty
            <tr><td colspan="7" class="empty">Aucune vente client sur cette période.</td></tr>
            @endforelse
            @if(count($customers))
            <tr class="total"><td colspan="2">TOTAL</td><td class="text-right">{{ $amount($total_sales) }}</td><td class="text-right">{{ $money($total_ca) }}</td><td colspan="3"></td></tr>
            @endif
        </tbody>
    </table>
@endsection
