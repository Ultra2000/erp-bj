@extends('reports.layout', ['title' => 'Dépenses'])

@php
    $money = fn ($v) => \App\Support\Num::money($v, $currency);
    $methods = ['cash' => 'Espèces', 'mobile_money' => 'Mobile Money', 'transfer' => 'Virement', 'check' => 'Chèque', 'other' => 'Autre'];
@endphp

@section('meta')
    @include('reports.partials.period', ['from' => $from, 'to' => $until])
    @if($categoryLabel)<div class="doc-line">Catégorie : {{ $categoryLabel }}</div>@endif
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Total des dépenses', 'value' => $money($total)],
        ['label' => 'Nombre', 'value' => \App\Support\Num::amount($count)],
    ]])

    @if($byCategory->count())
    <div class="section-title">Répartition par catégorie</div>
    <table class="data" style="width:60%;">
        @foreach($byCategory as $category => $amount)
        <tr><td>{{ $category }}</td><td class="text-right bold">{{ $money($amount) }}</td></tr>
        @endforeach
    </table>
    @endif

    <div class="section-title">Détail</div>
    <table class="data">
        <thead><tr>
            <th style="width:12%;">Date</th>
            <th style="width:20%;">Catégorie</th>
            <th style="width:24%;">Bénéficiaire</th>
            <th style="width:14%;">Mode</th>
            <th style="width:16%;" class="text-right">Montant</th>
            <th style="width:14%;">Pièce</th>
        </tr></thead>
        <tbody>
            @forelse($expenses as $e)
            <tr>
                <td>{{ \Illuminate\Support\Carbon::parse($e->spent_at)->format('d/m/Y') }}</td>
                <td>{{ $e->category?->name ?? '—' }}</td>
                <td>{{ $e->beneficiary_label ?? '—' }}@if($e->notes)<div class="sub">{{ $e->notes }}</div>@endif</td>
                <td>{{ $methods[$e->payment_method] ?? ($e->payment_method ?? '—') }}</td>
                <td class="text-right bold">{{ $money($e->amount) }}</td>
                <td>{{ $e->reference ?: '—' }}</td>
            </tr>
            @empty
            <tr><td colspan="6" class="empty">Aucune dépense sur cette période.</td></tr>
            @endforelse
            @if($count)
            <tr class="total"><td colspan="4">TOTAL</td><td class="text-right">{{ $money($total) }}</td><td></td></tr>
            @endif
        </tbody>
    </table>
@endsection
