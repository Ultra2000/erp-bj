@extends('reports.layout', ['title' => 'État des créances clients'])

@php $money = fn ($v) => \App\Support\Num::money($v, $company->currency); @endphp

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Total des créances', 'value' => $money($total), 'tone' => $total > 0 ? 'neg' : ''],
        ['label' => 'Clients débiteurs', 'value' => count($debtors)],
        ['label' => 'Factures impayées', 'value' => $totalInvoices],
    ]])

    <table class="data">
        <thead><tr>
            <th style="width:28%;">Client</th>
            <th style="width:16%;">Téléphone</th>
            <th style="width:10%;" class="text-right">Factures</th>
            <th style="width:18%;" class="text-right">Montant dû</th>
            <th style="width:14%;" class="text-right">Depuis le</th>
            <th style="width:14%;" class="text-right">Ancienneté</th>
        </tr></thead>
        <tbody>
            @forelse($debtors as $d)
            <tr>
                <td class="bold">{{ $d['name'] }}</td>
                <td>{{ $d['phone'] ?: '—' }}</td>
                <td class="text-right">{{ $d['debt_count'] }}</td>
                <td class="text-right bold neg">{{ $money($d['debt_total']) }}</td>
                <td class="text-right">{{ $d['oldest_date'] }}</td>
                <td class="text-right bold {{ $d['days'] > 30 ? 'neg' : ($d['days'] > 15 ? 'warn' : 'pos') }}">{{ $d['days'] }} j</td>
            </tr>
            @empty
            <tr><td colspan="6" class="empty">Aucune créance : toutes les factures clients sont soldées.</td></tr>
            @endforelse
            @if(count($debtors))
            <tr class="total"><td colspan="3">TOTAL DES CRÉANCES</td><td class="text-right">{{ $money($total) }}</td><td colspan="2"></td></tr>
            @endif
        </tbody>
    </table>
@endsection
