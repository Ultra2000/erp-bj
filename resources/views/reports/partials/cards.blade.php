{{-- Cartes de synthèse. $cards : liste de ['label', 'value', 'tone' => ?, 'sub' => ?] ; null est ignoré. --}}
@php $cards = array_values(array_filter($cards)); @endphp
<table class="cards"><tr>
    @foreach($cards as $card)
    <td style="width:{{ round(100 / count($cards), 2) }}%;">
        <div class="lbl">{{ $card['label'] }}</div>
        <div class="val {{ $card['tone'] ?? '' }}">{{ $card['value'] }}</div>
        @if(! empty($card['sub']))<div class="sub">{{ $card['sub'] }}</div>@endif
    </td>
    @endforeach
</tr></table>
