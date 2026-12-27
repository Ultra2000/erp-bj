@extends('reports.layout', ['title' => 'Tontine : état de l\'épargne'])

@php $money = fn ($v) => \App\Support\Num::money($v, $currency); @endphp

@section('content')
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Total épargné (dû aux clients)', 'value' => $money($total)],
        ['label' => 'Épargnants', 'value' => \App\Support\Num::amount($savers), 'sub' => 'Solde moyen : ' . $money($average)],
    ]])
    <div class="section-title">Mouvements : {{ $month }}</div>
    @include('reports.partials.cards', ['cards' => [
        ['label' => 'Dépôts', 'value' => '+ ' . $money($deposits_month), 'tone' => 'pos'],
        ['label' => 'Retraits', 'value' => '- ' . $money($withdrawals_month), 'tone' => 'neg'],
        ['label' => 'Utilisés (achats)', 'value' => ($used_month < 0 ? '+ ' : '- ') . $money(abs($used_month)), 'tone' => 'neg'],
    ]])

    <div class="section-title">Top épargnants ({{ $topSavers->count() }})</div>
    <table class="data">
        <thead><tr>
            <th style="width:8%;">Rang</th>
            <th style="width:50%;">Client</th>
            <th style="width:22%;">Téléphone</th>
            <th style="width:20%;" class="text-right">Solde</th>
        </tr></thead>
        <tbody>
            @forelse($topSavers as $i => $c)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td>{{ $c->name }}</td>
                <td>{{ $c->phone ?: '—' }}</td>
                <td class="text-right bold">{{ $money($c->savings_balance) }}</td>
            </tr>
            @empty
            <tr><td colspan="4" class="empty">Aucun client avec un solde d'épargne.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">Derniers mouvements</div>
    <table class="data">
        <thead><tr>
            <th style="width:16%;">Date</th>
            <th style="width:32%;">Client</th>
            <th style="width:20%;">Opération</th>
            <th style="width:16%;" class="text-right">Montant</th>
            <th style="width:16%;" class="text-right">Solde après</th>
        </tr></thead>
        <tbody>
            @forelse($recent as $t)
            <tr>
                <td>@dt($t->created_at, 'd/m/Y H:i')</td>
                <td>{{ $t->customer?->name ?? '—' }}</td>
                <td>{{ $t->history_label }}</td>
                <td class="text-right bold {{ $t->reversed_at ? 'void' : ($t->amount >= 0 ? 'pos' : 'neg') }}">{{ ($t->amount >= 0 ? '+' : '') . $money($t->amount) }}</td>
                <td class="text-right">{{ $money($t->balance_after) }}</td>
            </tr>
            @empty
            <tr><td colspan="5" class="empty">Aucun mouvement.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
