@extends('reports.layout', ['title' => 'Journal des ventes'])

@php $money = fn ($v) => \App\Support\Num::money($v, $company->currency); @endphp

@section('meta')
    @include('reports.partials.period', ['from' => $startDate, 'to' => $endDate])
@endsection

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Factures', 'value' => \App\Support\Num::amount($totals['count']), 'sub' => $totals['credit_notes_count'] > 0 ? $totals['credit_notes_count'] . ' avoir(s) déduit(s)' : ''],
        ['label' => 'Total HT', 'value' => $money($totals['total_ht'])],
        ['label' => 'TVA collectée', 'value' => $money($totals['total_tva'])],
        $totals['has_specific'] ? ['label' => 'Taxe spécifique', 'value' => $money($totals['total_specific'])] : null,
        $totals['has_aib'] ? ['label' => 'AIB', 'value' => $money($totals['total_aib'])] : null,
        ['label' => 'Total TTC', 'value' => $money($totals['total_ttc'])],
    ]])
    @if($totals['has_specific'])
    <div class="hint">Total TTC = HT + TVA + taxe spécifique.</div>
    @endif
@endsection
