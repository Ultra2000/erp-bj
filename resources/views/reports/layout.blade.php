{{--
    Modèle unique de tous les rapports : en-tête, style et pied de page.
    Un rapport fait @extends('reports.layout', ['title' => '…']) puis remplit
    « meta » (lignes sous le titre) et « content ». Les longues listes passent par $lists.
--}}
@php
    $generatedAt = $generatedAt ?? now();
    $logo = $company?->logo_path ? \Illuminate\Support\Facades\Storage::disk('public')->path($company->logo_path) : null;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $title }} - {{ $company?->name }}</title>
    @include('reports.partials.style')
    {{-- Aperçu dans le navigateur : largeur d'une page, texte plus grand --}}
    @if(empty($pdfMode))<style>body { max-width: 1000px; margin: 24px auto; padding: 0 16px; zoom: 1.3; }</style>@endif
</head>
<body>
    <div class="header">
        <table><tr>
            <td style="width:55%;">
                @if($logo && is_file($logo))
                <img src="{{ empty($pdfMode) ? asset('storage/' . $company->logo_path) : $logo }}" alt="" class="logo">
                @endif
                <div class="company-name">{{ $company?->name ?: 'Votre entreprise' }}</div>
                <div class="company-details">
                    @if($company?->address){{ $company->address }}<br>@endif
                    @if($company?->phone)Tél : {{ $company->phone }}@endif
                    @if($company?->phone && $company?->email) &bull; @endif
                    @if($company?->email){{ $company->email }}@endif
                    @if($company?->tax_number)<br>{{ $company->getTaxIdLabel() }} : {{ $company->tax_number }}@endif
                </div>
            </td>
            <td class="doc">
                <div class="doc-title">{{ mb_strtoupper($title) }}</div>
                @yield('meta')
                <div class="doc-line">Généré le @dt($generatedAt)</div>
            </td>
        </tr></table>
    </div>

    @yield('content')

    @if(! empty($pdfMode))
        @if(! empty($lists))<div id="report-lists" style="height:1px;"></div>@endif
    @else
        @foreach($lists ?? [] as $list)
            @include('reports.partials.list', ['list' => $list])
        @endforeach
        <div class="footer">{{ $company?->name }} &bull; Généré le @dt($generatedAt) &bull; Document interne</div>
    @endif
</body>
</html>
