{{-- Style commun à tous les rapports. Les couleurs viennent de App\Support\Pdf\ReportPdf. --}}
@php
    $brand = \App\Support\Pdf\ReportPdf::BRAND;
    $dark = \App\Support\Pdf\ReportPdf::BRAND_DARK;
    $light = \App\Support\Pdf\ReportPdf::BRAND_LIGHT;
    $border = \App\Support\Pdf\ReportPdf::BRAND_BORDER;
    $tones = \App\Support\Pdf\ReportPdf::TONES;
@endphp
<style>
    @page { margin: 14mm 14mm 17mm 14mm; }
    /* Pas de « * » ici : dompdf l'appliquerait aussi à @page et les marges disparaîtraient */
    body, div, table, tr, th, td { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: 'Inter', 'DejaVu Sans', Helvetica, Arial, sans-serif; font-size: 9px; color: #1e293b; line-height: 1.4; }
    table { width: 100%; border-collapse: collapse; }

    .header { background-color: {{ $light }}; border: 1px solid {{ $border }}; border-left: 4px solid {{ $brand }}; padding: 11px 14px; margin-bottom: 14px; }
    .header td { vertical-align: top; }
    .logo { max-height: 42px; max-width: 120px; margin-bottom: 5px; }
    .company-name { font-size: 15px; font-weight: bold; color: {{ $dark }}; margin-bottom: 2px; }
    .company-details { font-size: 8px; color: #555; line-height: 1.5; }
    .doc { text-align: right; }
    .doc-title { font-size: 14px; font-weight: bold; color: {{ $brand }}; margin-bottom: 3px; }
    .doc-line { font-size: 9px; color: #555; }

    .cards { margin-bottom: 12px; }
    .cards td { border: 1px solid #e2e8f0; border-top: 2px solid {{ $brand }}; padding: 7px 9px; vertical-align: top; }
    .lbl { font-size: 7px; text-transform: uppercase; color: #64748b; }
    .val { font-size: 12px; font-weight: bold; color: {{ $dark }}; margin-top: 2px; white-space: nowrap; }
    .sub { font-size: 7.5px; color: #64748b; }

    .section-title { font-size: 10px; font-weight: bold; color: {{ $brand }}; text-transform: uppercase; margin: 12px 0 5px; page-break-after: avoid; }
    .section-title.danger { color: {{ $tones['neg'] }}; }

    table.data th { background-color: {{ $light }}; border-bottom: 1.5px solid {{ $brand }}; color: {{ $dark }}; font-size: 7.5px; text-transform: uppercase; text-align: left; padding: 5px 4px; }
    table.data td { border-bottom: 1px solid #e2e8f0; padding: 3px 4px; vertical-align: top; }
    table.data tr { page-break-inside: avoid; }
    table.data tr.group td { font-weight: bold; color: {{ $dark }}; border-bottom-color: {{ $border }}; padding-top: 8px; }
    table.data tr.total td, table.data tfoot td { background-color: {{ $light }}; border-top: 1.5px solid {{ $brand }}; font-weight: bold; color: {{ $dark }}; }

    .cols > tbody > tr > td { width: 50%; vertical-align: top; }
    .cols .left { padding-right: 7px; }
    .cols .right { padding-left: 7px; }

    .note { background-color: #fffbeb; border-left: 3px solid #f59e0b; color: #78350f; padding: 6px 9px; font-size: 8px; margin: 8px 0; }
    .hint { color: #64748b; font-size: 8px; margin: 4px 0; }
    .empty { text-align: center; color: #64748b; padding: 12px !important; }
    .footer { margin-top: 16px; border-top: 1px solid #e2e8f0; padding-top: 6px; font-size: 7.5px; color: #64748b; }

    .text-right { text-align: right !important; white-space: nowrap; }
    .text-center { text-align: center !important; }
    .bold { font-weight: bold; }
    @foreach($tones as $tone => $color)
    .{{ $tone }} { color: {{ $color }} !important; }
    @endforeach
    .void { text-decoration: line-through; }
</style>
