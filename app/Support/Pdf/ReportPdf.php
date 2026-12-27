<?php

namespace App\Support\Pdf;

use App\Support\DateHelper;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfWrapper;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Http\Response;

/**
 * Fabrique tous les rapports PDF avec la même identité :
 *  - l'en-tête, les couleurs et les cartes viennent de resources/views/reports/layout ;
 *  - les longues listes (ReportList, donnée « lists ») sont dessinées ici ;
 *  - le pied de page et « Page 1 / 3 » sont ajoutés sur chaque page.
 *
 * Pour changer la couleur de tous les rapports : BRAND, BRAND_DARK et BRAND_LIGHT.
 */
class ReportPdf
{
    public const BRAND = '#0f766e';
    public const BRAND_DARK = '#134e4a';
    public const BRAND_LIGHT = '#f0fdfa';
    public const BRAND_BORDER = '#99f6e4';

    public const TONES = [
        'pos' => '#047857',
        'neg' => '#b91c1c',
        'warn' => '#b45309',
        'muted' => '#64748b',
        'void' => '#94a3b8',
    ];

    private const TEXT = '#1e293b';
    private const LINE = '#e2e8f0';
    private const MARGIN = 39.7;        // 14 mm, comme @page dans reports/partials/style
    private const MARGIN_BOTTOM = 48.2; // 17 mm
    private const SIZE = 6.75;
    private const LEADING = 9.0;
    private const PAD = 3.0;

    private DomPdfWrapper $pdf;

    private Canvas $canvas;

    private FontMetrics $metrics;

    private float $y = 0;

    /** Titre du groupe en cours (jour, fournisseur), rappelé en haut de page. */
    private ?string $group = null;

    private function __construct(string $view, array $data, string $orientation)
    {
        $lists = $data['lists'] ?? [];
        $html = view($view, $data + ['pdfMode' => true, 'generatedAt' => now()])->render();

        $this->pdf = Pdf::loadHTML($html)->setPaper('a4', $orientation);
        $dompdf = $this->pdf->getDomPDF();
        $this->metrics = $dompdf->getFontMetrics();
        $this->useBundledFont();

        $anchor = null;
        $dompdf->setCallbacks([['event' => 'begin_frame', 'f' => function ($frame) use (&$anchor) {
            $node = $frame->get_node();
            if ($node instanceof \DOMElement && $node->getAttribute('id') === 'report-lists') {
                $anchor = (float) $frame->get_position('y');
            }
        }]]);

        $this->pdf->render();
        $this->canvas = $dompdf->getCanvas();
        $this->y = $anchor ?? self::MARGIN;

        foreach ($lists as $list) {
            $this->drawList($list);
        }

        $this->drawFooters($data);
    }

    public static function make(string $view, array $data, string $orientation = 'portrait'): self
    {
        return new self($view, $data, $orientation);
    }

    public function output(): string
    {
        return $this->pdf->output();
    }

    public function download(string $filename): Response
    {
        return $this->pdf->download($filename);
    }

    public function stream(string $filename): Response
    {
        return $this->pdf->stream($filename);
    }

    /**
     * storage/fonts/installed-fonts.json contient des chemins du poste où les
     * polices ont été installées : on pointe vers les fichiers livrés avec l'application.
     */
    private function useBundledFont(): void
    {
        $fonts = [];
        foreach (['normal' => 'inter_normal_*.ttf', 'bold' => 'inter_bold_*.ttf'] as $style => $pattern) {
            if ($file = glob(storage_path('fonts/' . $pattern))[0] ?? null) {
                $fonts[$style] = substr(str_replace('\\', '/', $file), 0, -4);
            }
        }

        if (count($fonts) === 2) {
            // En mémoire seulement : setFontFamily() réécrirait installed-fonts.json, suivi par git
            (function (array $fonts) {
                $this->userFonts['inter'] = $fonts + ($this->userFonts['inter'] ?? []);
                unset($this->fontFamilies);
            })->call($this->metrics, $fonts);
        }
    }

    private function drawList(ReportList $list): void
    {
        $this->group = null;
        $columns = $this->placeColumns($list->columns);
        $accent = $list->danger ? self::TONES['neg'] : self::BRAND;

        $this->y += 8;
        // Le titre n'est jamais laissé seul en bas de page
        if ($this->y + 60 > $this->bottom()) {
            $this->newPage();
        }

        if ($list->title !== '') {
            $this->text(self::MARGIN, $this->y, mb_strtoupper($list->title), 7.5, $accent, true);
            $this->y += 14;
        }
        $this->drawHead($columns, $accent);

        $drawn = 0;
        foreach ($list->rows as $row) {
            if (is_string($row)) {
                $this->drawGroup($row, $columns, $accent);
                $this->group = $row;
                $drawn = 0;

                continue;
            }
            $this->drawRow($row, $columns, $accent, $drawn++ % 2 === 1);
            $empty = false;
        }

        if ($empty ?? true) {
            $this->text(self::MARGIN + self::PAD, $this->y + 5, $list->empty, self::SIZE, self::TONES['muted']);
            $this->y += 18;
        } elseif ($list->total) {
            $this->drawRow($list->total, $columns, $accent, false, true);
        }

        $this->y += 6;
    }

    private function drawHead(array $columns, string $accent): void
    {
        $lines = array_map(fn ($c) => $this->wrap(mb_strtoupper($c['label']), $c['w'] - 2 * self::PAD, 5.6, true), $columns);
        $height = max(array_map('count', $lines)) * 7.5 + 6;

        $this->canvas->filled_rectangle(self::MARGIN, $this->y, $this->width(), $height, $this->rgb($accent === self::BRAND ? self::BRAND_LIGHT : '#fef2f2'));
        foreach ($columns as $i => $column) {
            foreach ($lines[$i] as $n => $line) {
                $this->aligned($column, $this->y + 3 + $n * 7.5, $line, 5.6, $accent === self::BRAND ? self::BRAND_DARK : $accent, true);
            }
        }
        $this->y += $height;
        $this->rule($accent, 1.2);
    }

    private function drawGroup(string $title, array $columns, string $accent): void
    {
        if ($this->y + 40 > $this->bottom()) {
            $this->newPage();
            $this->drawHead($columns, $accent);
        }
        $this->text(self::MARGIN + self::PAD, $this->y + 6, $title, 7.2, self::BRAND_DARK, true);
        $this->y += 18;
        $this->rule(self::BRAND_BORDER, 0.8);
    }

    private function drawRow(array $row, array $columns, string $accent, bool $zebra, bool $total = false): void
    {
        $cells = [];
        $height = 0;
        foreach ($columns as $i => $column) {
            $cell = ReportList::cell($row[$i] ?? '');
            $bold = $cell['bold'] || $total;
            // Un montant ne passe jamais à la ligne ; un nom long, oui
            $cell['lines'] = $column['align'] === 'left'
                ? $this->wrap($cell['text'], $column['w'] - 2 * self::PAD, self::SIZE, $bold)
                : [$cell['text']];
            $cell['subs'] = $cell['sub'] ? $this->wrap($cell['sub'], $column['w'] - 2 * self::PAD, 5.8, false) : [];
            $cell['bold'] = $bold;
            $cells[$i] = $cell;
            $height = max($height, count($cell['lines']) * self::LEADING + count($cell['subs']) * 7.5);
        }
        $height += 5;

        if ($this->y + $height > $this->bottom()) {
            $this->newPage();
            $this->drawHead($columns, $accent);
            if ($this->group !== null && ! $total) {
                $this->drawGroup($this->group . ' (suite)', $columns, $accent);
            }
        }
        if ($total || $zebra) {
            $this->canvas->filled_rectangle(self::MARGIN, $this->y, $this->width(), $height, $this->rgb($total ? self::BRAND_LIGHT : '#f8fafc'));
        }
        if ($total) {
            $this->rule($accent, 1);
        }

        foreach ($cells as $i => $cell) {
            $color = self::TONES[$cell['tone']] ?? ($total ? self::BRAND_DARK : self::TEXT);
            $y = $this->y + 2.8;
            foreach ($cell['lines'] as $line) {
                [$x, $w] = $this->aligned($columns[$i], $y, $line, self::SIZE, $color, $cell['bold']);
                if ($cell['tone'] === 'void') {
                    $this->canvas->line($x, $y + 4.6, $x + $w, $y + 4.6, $this->rgb($color), 0.5);
                }
                $y += self::LEADING;
            }
            foreach ($cell['subs'] as $line) {
                $this->aligned($columns[$i], $y, $line, 5.8, self::TONES['muted'], false);
                $y += 7.5;
            }
        }

        $this->y += $height;
        $this->rule(self::LINE, 0.4);
    }

    private function drawFooters(array $data): void
    {
        $company = $data['company'] ?? null;
        $font = $this->metrics->getFont('Inter', 'normal') ?? $this->metrics->getFont('DejaVu Sans', 'normal');
        $y = $this->canvas->get_height() - 32;
        $text = implode('  •  ', array_filter([
            $company?->name,
            'Généré le ' . DateHelper::fmt($data['generatedAt'] ?? now()),
            'Document interne',
        ]));

        $this->canvas->page_text(self::MARGIN, $y, $this->fit($text, $this->width() - 70, 5.8), $this->font($text, false), 5.8, $this->rgb(self::TONES['muted']));
        $this->canvas->page_text($this->canvas->get_width() - self::MARGIN - 45, $y, 'Page {PAGE_NUM} / {PAGE_COUNT}', $font, 5.8, $this->rgb(self::TONES['muted']));
    }

    /** @return array<int, array{label: string, align: string, x: float, w: float}> */
    private function placeColumns(array $columns): array
    {
        $x = self::MARGIN;
        $sum = array_sum(array_column($columns, 'width'));

        return array_map(function (array $column) use (&$x, $sum) {
            $w = $this->width() * $column['width'] / $sum;
            $placed = ['label' => $column['label'], 'align' => $column['align'] ?? 'left', 'x' => $x, 'w' => $w];
            $x += $w;

            return $placed;
        }, array_values($columns));
    }

    /** Écrit un texte dans sa colonne, en le réduisant s'il est trop large. @return array{0: float, 1: float} */
    private function aligned(array $column, float $y, string $text, float $size, string $color, bool $bold): array
    {
        $room = $column['w'] - 2 * self::PAD;
        $width = $this->textWidth($text, $size, $bold);
        if ($width > $room && $width > 0) {
            $size *= $room / $width;
            $width = $room;
        }
        $x = $column['x'] + self::PAD + match ($column['align']) {
            'right' => $room - $width,
            'center' => ($room - $width) / 2,
            default => 0,
        };
        $this->text($x, $y, $text, $size, $color, $bold);

        return [$x, $width];
    }

    /** @return array<int, string> */
    private function wrap(string $text, float $room, float $size, bool $bold): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($this->textWidth($text, $size, $bold) <= $room) {
            return [$text];
        }

        $lines = [];
        $line = '';
        foreach (explode(' ', $text) as $word) {
            // Un mot (code, référence) plus large que la colonne est coupé
            while ($this->textWidth($word, $size, $bold) > $room && mb_strlen($word) > 1) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $cut = max(1, (int) floor(mb_strlen($word) * $room / $this->textWidth($word, $size, $bold)));
                while ($cut > 1 && $this->textWidth(mb_substr($word, 0, $cut), $size, $bold) > $room) {
                    $cut--;
                }
                $lines[] = mb_substr($word, 0, $cut);
                $word = mb_substr($word, $cut);
            }
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && $this->textWidth($try, $size, $bold) > $room) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }

        return $line === '' ? $lines : [...$lines, $line];
    }

    private function fit(string $text, float $room, float $size): string
    {
        while ($this->textWidth($text, $size, false) > $room && mb_strlen($text) > 1) {
            $text = mb_substr($text, 0, -2) . '…';
        }

        return $text;
    }

    private function text(float $x, float $y, string $text, float $size, string $color, bool $bold = false): void
    {
        if ($text !== '') {
            $this->canvas->text($x, $y, $text, $this->font($text, $bold), $size, $this->rgb($color));
        }
    }

    private function textWidth(string $text, float $size, bool $bold): float
    {
        return $text === '' ? 0.0 : $this->metrics->getTextWidth($text, $this->font($text, $bold), $size);
    }

    /** Inter, ou DejaVu Sans si le texte contient des caractères qu'Inter n'a pas. */
    private function font(string $text, bool $bold): string
    {
        $style = $bold ? 'bold' : 'normal';
        $inter = preg_match('/[^\x{0000}-\x{024F}\x{2010}-\x{2026}\x{20AC}\x{2212}]/u', $text) === 0
            ? $this->metrics->getFont('Inter', $style)
            : null;

        return $inter ?? $this->metrics->getFont('DejaVu Sans', $style);
    }

    private function rule(string $color, float $weight): void
    {
        $this->canvas->line(self::MARGIN, $this->y, self::MARGIN + $this->width(), $this->y, $this->rgb($color), $weight);
    }

    private function newPage(): void
    {
        $this->canvas->new_page();
        $this->y = self::MARGIN;
    }

    private function width(): float
    {
        return $this->canvas->get_width() - 2 * self::MARGIN;
    }

    private function bottom(): float
    {
        return $this->canvas->get_height() - self::MARGIN_BOTTOM;
    }

    /** @return array{0: float, 1: float, 2: float} */
    private function rgb(string $hex): array
    {
        return array_map(fn (string $part) => hexdec($part) / 255, str_split(ltrim($hex, '#'), 2));
    }
}
