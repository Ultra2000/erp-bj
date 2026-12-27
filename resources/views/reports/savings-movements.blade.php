@extends('reports.layout', ['title' => 'Mouvements d\'épargne'])

@php $money = fn ($v) => \App\Support\Num::money($v, $currency); @endphp

@section('meta')
    @include('reports.partials.period', ['from' => $from, 'to' => $until])
    @if($typeLabel)<div class="doc-line">Type : {{ $typeLabel }}</div>@endif
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Mouvements', 'value' => \App\Support\Num::amount($count)],
        ['label' => 'Dépôts', 'value' => '+ ' . $money($deposits), 'tone' => 'pos'],
        ['label' => 'Retraits', 'value' => '- ' . $money($withdrawals), 'tone' => 'neg'],
        ['label' => 'Utilisés (achats)', 'value' => ($purchases < 0 ? '+ ' : '- ') . $money(abs($purchases)), 'tone' => 'neg'],
    ]])
@endsection
