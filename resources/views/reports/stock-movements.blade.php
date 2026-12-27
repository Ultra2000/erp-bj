@extends('reports.layout', ['title' => 'Mouvements de stock'])

@php $qty = fn ($v) => \App\Support\Num::qty($v); @endphp

@section('meta')
    @include('reports.partials.period', ['from' => $startDate, 'to' => $endDate])
    <div class="doc-line">{{ $warehouse ? 'Entrepôt : ' . $warehouse->name : 'Tous les entrepôts' }}</div>
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Mouvements', 'value' => \App\Support\Num::amount($stats['count'])],
        ['label' => 'Entrées', 'value' => '+' . $qty($stats['in']), 'tone' => 'pos', 'sub' => $stats['in_count'] . ' mouvement(s), hors transferts'],
        ['label' => 'Sorties', 'value' => $qty($stats['out']), 'tone' => 'neg', 'sub' => $stats['out_count'] . ' mouvement(s), hors transferts'],
        ['label' => 'Transferts', 'value' => '+' . $qty($stats['transfer_in']) . ' / ' . $qty($stats['transfer_out']), 'sub' => 'reçus / envoyés'],
    ]])
@endsection
