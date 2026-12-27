@extends('reports.layout', ['title' => 'Synthèse tontine'])

@php
    $money = fn ($v) => \App\Support\Num::money($v, $currency);
    $tables = [
        ['Collecte par tontinier', 'Tontinier', $agentRows, 'Aucune collecte.'],
        ['Collecte par zone', 'Zone', $zoneRows, 'Aucune collecte par zone.'],
    ];
@endphp

@section('meta')
    @include('reports.partials.period', ['from' => $start, 'to' => $end])
    <div class="doc-line">{{ $total_ops }} opération(s)</div>
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Dépôts collectés', 'value' => '+ ' . $money($deposited), 'tone' => 'pos', 'sub' => $deposited_nb . ' dépôt(s)'],
        ['label' => 'Retraits', 'value' => '- ' . $money($withdrawn), 'tone' => 'neg', 'sub' => $withdrawn_nb . ' retrait(s)'],
        ['label' => 'Utilisés (achats)', 'value' => ($used < 0 ? '+ ' : '- ') . $money(abs($used)), 'tone' => 'neg'],
        ['label' => 'Frais de tenue', 'value' => $money($fees), 'sub' => $fees_nb . ' compte(s)'],
    ]])

    @foreach($tables as [$heading, $who, $rows, $empty])
    <div class="section-title">{{ $heading }}</div>
    <table class="data">
        <thead><tr><th style="width:55%;">{{ $who }}</th><th style="width:20%;" class="text-right">Dépôts</th><th style="width:25%;" class="text-right">Collecté</th></tr></thead>
        <tbody>
            @forelse($rows as $row)
            <tr><td class="bold">{{ $row['name'] }}</td><td class="text-right">{{ \App\Support\Num::amount($row['nb']) }}</td><td class="text-right bold">{{ $money($row['total']) }}</td></tr>
            @empty
            <tr><td colspan="3" class="empty">{{ $empty }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @endforeach
@endsection
