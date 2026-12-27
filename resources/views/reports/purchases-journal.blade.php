@extends('reports.layout', ['title' => 'Journal des achats'])

@php $money = fn ($v) => \App\Support\Num::money($v, $company->currency); @endphp

@section('meta')
    @include('reports.partials.period', ['from' => $startDate, 'to' => $endDate])
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Achats', 'value' => \App\Support\Num::amount($totals['count'])],
        ['label' => 'Total HT', 'value' => $money($totals['total_ht'])],
        ['label' => 'TVA déductible', 'value' => $money($totals['total_tva'])],
        ['label' => 'Total TTC', 'value' => $money($totals['total_ttc'])],
    ]])
@endsection
