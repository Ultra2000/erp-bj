{{-- Affichage à l'écran d'une ReportList ; dans le PDF, elle est dessinée par ReportPdf. --}}
@php $hasRows = false; $width = array_sum(array_column($list->columns, 'width')); @endphp
@if($list->title !== '')<div class="section-title {{ $list->danger ? 'danger' : '' }}">{{ $list->title }}</div>@endif
<table class="data">
    <thead><tr>
        @foreach($list->columns as $column)
        <th style="width:{{ round($column['width'] / $width * 100, 2) }}%;" class="text-{{ $column['align'] ?? 'left' }}">{{ $column['label'] }}</th>
        @endforeach
    </tr></thead>
    <tbody>
        @foreach($list->rows as $row)
            @if(is_string($row))
            <tr class="group"><td colspan="{{ count($list->columns) }}">{{ $row }}</td></tr>
            @else
            @php $hasRows = true; @endphp
            @include('reports.partials.row', ['row' => $row, 'class' => ''])
            @endif
        @endforeach
        @if(! $hasRows)
        <tr><td colspan="{{ count($list->columns) }}" class="empty">{{ $list->empty }}</td></tr>
        @elseif($list->total)
        @include('reports.partials.row', ['row' => $list->total, 'class' => 'total'])
        @endif
    </tbody>
</table>
