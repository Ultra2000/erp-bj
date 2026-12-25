<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 10mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #111827; margin: 0; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        tr { page-break-inside: avoid; }
        td { height: 26mm; padding: 6px 4px; border: 1px dashed #cbd5e1; text-align: center; vertical-align: middle; }
        td.empty { border: 0; }
        .name { font-weight: bold; font-size: 10px; line-height: 1.15; }
        .price { font-weight: bold; font-size: 14px; margin-top: 2px; }
        .bars { margin: 5px auto 0; }
        .code { font-size: 9px; margin-top: 2px; }
        .foot { margin-top: 8px; font-size: 8px; text-align: right; color: #6b7280; }
    </style>
</head>
<body>
@php
    // Largeur utile d'une étiquette (px) : les barres se resserrent pour y tenir, sans dépasser 1,5 px
    $room = 718 / $columns - 30;
    $bars = [];
    foreach ($labels as $product) {
        if (! isset($bars[$product->id])) {
            preg_match('/width:([\d.]+)px/', DNS1D::getBarcodeHTML($product->scan_code, 'C128', 1, 38), $match);
            $modules = (float) ($match[1] ?? 0);
            $width = $modules ? min(1.5, round($room / $modules, 3)) : 1;
            $bars[$product->id] = ['size' => ceil($modules * $width), 'html' => DNS1D::getBarcodeHTML($product->scan_code, 'C128', $width, 38)];
        }
    }
@endphp
<table>
    @foreach (array_chunk($labels, $columns) as $row)
        <tr>
            @foreach ($row as $product)
                <td>
                    <div class="name">{{ Str::limit($product->name, $columns > 3 ? 24 : 34) }}</div>
                    @if ($showPrice)
                        <div class="price">{{ $prices[$product->id] }}</div>
                    @endif
                    <div class="bars" style="width: {{ $bars[$product->id]['size'] }}px;">{!! $bars[$product->id]['html'] !!}</div>
                    <div class="code">{{ $product->scan_code }}</div>
                </td>
            @endforeach
            @for ($i = count($row); $i < $columns; $i++)
                <td class="empty"></td>
            @endfor
        </tr>
    @endforeach
</table>
<div class="foot">Imprimé le @dt($generatedAt)</div>
</body>
</html>
