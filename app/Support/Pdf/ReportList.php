<?php

namespace App\Support\Pdf;

/**
 * Longue liste d'un rapport (journal, état des stocks, mouvements…).
 *
 * Elle est décrite une seule fois ici, puis dessinée directement dans le PDF par
 * ReportPdf : la mise en page HTML de plusieurs milliers de lignes prendrait trop
 * de temps et de mémoire. À l'écran, elle est affichée par reports/partials/list.
 *
 * Une ligne est un tableau de cellules, ou un simple texte pour un titre de groupe.
 * Une cellule est un texte, ou un tableau :
 *   ['text' => '…', 'tone' => 'pos|neg|warn|muted|void', 'bold' => true, 'sub' => 'petite ligne grise']
 */
class ReportList
{
    /**
     * @param array<int, array{label: string, width: float|int, align?: string}> $columns largeurs en %
     * @param iterable<array|string> $rows
     * @param array<int, string|array>|null $total
     */
    public function __construct(
        public string $title,
        public array $columns,
        public iterable $rows,
        public ?array $total = null,
        public string $empty = 'Aucune ligne sur cette période.',
        public bool $danger = false,
    ) {
    }

    /** @return array{text: string, tone: ?string, bold: bool, sub: ?string} */
    public static function cell(string|int|float|array|null $cell): array
    {
        $cell = is_array($cell) ? $cell : ['text' => $cell];

        return [
            'text' => (string) ($cell['text'] ?? ''),
            'tone' => $cell['tone'] ?? null,
            'bold' => (bool) ($cell['bold'] ?? false),
            'sub' => ($cell['sub'] ?? '') !== '' ? (string) $cell['sub'] : null,
        ];
    }
}
