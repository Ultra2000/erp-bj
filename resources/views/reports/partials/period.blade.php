{{-- Période du rapport. $from / $to : jours « Y-m-d » ou dates locales, sans conversion d'heure. --}}
<div class="doc-line">Du {{ \Illuminate\Support\Carbon::parse($from)->format('d/m/Y') }} au {{ \Illuminate\Support\Carbon::parse($to)->format('d/m/Y') }}</div>
