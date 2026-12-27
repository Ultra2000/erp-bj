<tr class="{{ $class }}">
    @foreach($list->columns as $i => $column)
    @php $cell = \App\Support\Pdf\ReportList::cell($row[$i] ?? ''); @endphp
    <td class="text-{{ $column['align'] ?? 'left' }} {{ $cell['tone'] }} {{ $cell['bold'] ? 'bold' : '' }}">{{ $cell['text'] }}@if($cell['sub'])<div class="sub">{{ $cell['sub'] }}</div>@endif</td>
    @endforeach
</tr>
