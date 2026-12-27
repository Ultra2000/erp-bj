@extends('reports.layout', ['title' => 'Relevé d\'épargne'])

@php $money = fn ($v) => \App\Support\Num::money($v, $currency); @endphp

@section('meta')
    @include('reports.partials.period', ['from' => $start, 'to' => $end])
@endsection

@section('content')
    <table class="cards"><tr><td>
        <div class="lbl">Client</div>
        <div class="val">{{ $customer->name }}</div>
        <div class="sub">
            @if($customer->phone)Tél : {{ $customer->phone }}@endif
            @if($customer->registration_number) &bull; IFU : {{ $customer->registration_number }}@endif
        </div>
    </td></tr></table>

    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Solde d\'ouverture', 'value' => $money($opening)],
        ['label' => 'Dépôts', 'value' => '+ ' . $money($deposits), 'tone' => 'pos'],
        ['label' => 'Retraits', 'value' => '- ' . $money($withdrawals), 'tone' => 'neg'],
        ['label' => 'Utilisés (achats)', 'value' => ($purchases < 0 ? '+ ' : '- ') . $money(abs($purchases)), 'tone' => 'neg'],
        ['label' => 'Solde de clôture', 'value' => $money($closing)],
    ]])

    <table class="data">
        <thead><tr>
            <th style="width:16%;">Date</th>
            <th style="width:24%;">Opération</th>
            <th style="width:20%;" class="text-right">Montant</th>
            <th style="width:20%;" class="text-right">Solde après</th>
            <th style="width:20%;">Opérateur</th>
        </tr></thead>
        <tbody>
            <tr>
                <td>{{ $start->format('d/m/Y') }}</td>
                <td colspan="2">Solde d'ouverture</td>
                <td class="text-right bold">{{ $money($opening) }}</td>
                <td></td>
            </tr>
            @forelse($movements as $t)
            <tr>
                <td>@dt($t->created_at, 'd/m/Y H:i')</td>
                <td>{{ $t->history_label }}@if($t->notes)<div class="sub">{{ $t->notes }}</div>@endif</td>
                <td class="text-right bold {{ $t->is_neutral ? 'void' : ($t->amount >= 0 ? 'pos' : 'neg') }}">{{ ($t->amount >= 0 ? '+' : '') . \App\Support\Num::amount($t->amount) }}</td>
                <td class="text-right">{{ $money($t->running_balance) }}</td>
                <td>{{ $t->createdBy?->name ?? '—' }}</td>
            </tr>
            @empty
            <tr><td colspan="5" class="empty">Aucun mouvement sur cette période.</td></tr>
            @endforelse
            <tr class="total"><td colspan="3">Solde de clôture</td><td class="text-right">{{ $money($closing) }}</td><td></td></tr>
        </tbody>
    </table>

    <div class="hint">Document interne non fiscal.</div>
@endsection
