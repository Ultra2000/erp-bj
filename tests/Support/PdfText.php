<?php

namespace Tests\Support;

/** Relit le texte réellement écrit dans un PDF produit par dompdf. */
class PdfText
{
    /** Texte de tout le document, un seul espace entre les morceaux. */
    public static function of(string $pdf): string
    {
        expect($pdf)->toStartWith('%PDF');

        return implode(' ', self::pages($pdf));
    }

    /** @return array<int, string> texte de chaque flux de page */
    public static function pages(string $pdf): array
    {
        $pages = [];
        // Pas de « \r? » avant endstream : l'octet \r peut être le dernier des données compressées
        preg_match_all('/stream\r?\n(.*?)\nendstream/s', $pdf, $streams);

        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);
            if ($content === false || ! str_contains($content, 'BT ')) {
                continue;
            }
            preg_match_all('/\(((?:\\\\.|[^\\\\)])*)\)/s', $content, $strings);
            $text = implode(' ', array_map(
                fn ($s) => mb_convert_encoding(preg_replace('/\\\\(.)/s', '$1', str_replace('\\r', "\r", $s)), 'UTF-8', 'UTF-16BE'),
                $strings[1],
            ));
            $pages[] = preg_replace('/\s+/u', ' ', $text);
        }

        return $pages;
    }
}
