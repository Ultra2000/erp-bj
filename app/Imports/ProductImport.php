<?php

namespace App\Imports;

use App\Models\Product;
use App\Models\Supplier;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Illuminate\Support\Facades\Log;

class ProductImport extends DefaultValueBinder implements ToCollection, WithHeadingRow, WithChunkReading, WithCustomValueBinder
{
    private const NAME_COLUMNS = ['nom', 'name', 'article', 'produit', 'designation'];
    private const VAT_GROUPS = ['A', 'B', 'C', 'D', 'E', 'F', 'S', 'AA', 'Z', 'O'];

    protected int $companyId;
    protected int $importedCount = 0;
    protected int $updatedCount = 0;
    protected int $skippedCount = 0;
    protected array $importErrors = [];
    protected array $warnings = [];
    protected array $seen = [];
    protected int $currentRow = 1; // 1 = heading row

    public function __construct(int $companyId, protected bool $isCsv = false)
    {
        $this->companyId = $companyId;
    }

    public function collection(Collection $rows)
    {
        foreach ($rows as $row) {
            $this->currentRow++;
            $row = $this->normalizeRow($row);

            if ($row->every(fn ($value) => trim((string) $value) === '')) {
                continue;
            }

            try {
                $this->importRow($row, $this->currentRow);
            } catch (\InvalidArgumentException $e) {
                $this->skip($this->currentRow, $row, $e->getMessage());
            } catch (\Exception $e) {
                Log::error("Import produit erreur ligne {$this->currentRow}", ['error' => $e->getMessage()]);
                $this->skip($this->currentRow, $row, 'Enregistrement impossible. Vérifiez les valeurs de la ligne.');
            }
        }
    }

    /**
     * Crée le produit, ou met à jour celui qui porte le même code-barres ou le même
     * nom. Une mise à jour ne touche que les cases remplies du fichier : une colonne
     * absente ou vide laisse la fiche comme elle est.
     */
    protected function importRow(Collection $row, int $rowNum): void
    {
        $name = $this->text($row, self::NAME_COLUMNS);
        if ($name === null) {
            throw new \InvalidArgumentException("Nom du produit manquant (colonne 'nom' vide ou introuvable).");
        }

        $barcode = $this->text($row, ['code_barre', 'codebarre', 'barcode', 'ean', 'code_barres']);
        $this->rejectRepeatedLine($name, $barcode, $rowNum);

        $product = ($barcode ? $this->products()->where('barcode', $barcode)->first() : null)
            ?? $this->products()->where('name', $name)->first();

        $price = $this->number($row, ['prix_vente', 'prix', 'pv', 'price', 'prix_de_vente'], 'Prix de vente');
        if ($price === 0.0 || ($price === null && ! $product)) {
            throw new \InvalidArgumentException('Prix de vente manquant ou invalide.');
        }

        $vat = $this->number($row, ['tva', 'tax'], 'TVA');
        $wholesalePrice = $this->number($row, ['prix_gros', 'wholesale'], 'Prix de gros');
        $pricesTtc = $this->text($row, ['prix_ttc', 'ttc']);
        $stock = $this->number($row, ['stock', 'quantite', 'qty', 'qte'], 'Stock');
        $supplierName = $this->text($row, ['fournisseur', 'supplier']);
        $supplier = $supplierName ? Supplier::where('company_id', $this->companyId)->where('name', $supplierName)->first() : null;
        $vatGroup = strtoupper((string) $this->text($row, ['groupe_tva', 'vat_category', 'categorie_tva']));
        if ($vatGroup !== '' && ! in_array($vatGroup, self::VAT_GROUPS, true)) {
            throw new \InvalidArgumentException("Groupe de TVA « {$vatGroup} » inconnu.");
        }

        $filled = array_filter([
            'name' => $name,
            'barcode' => $barcode,
            'description' => $this->text($row, ['description', 'desc']),
            'price' => $price,
            'purchase_price' => $this->number($row, ['prix_achat', 'pa', 'cout', 'prix_dachat', 'cost'], "Prix d'achat"),
            'vat_rate_sale' => $this->number($row, ['tva_vente'], 'TVA de vente') ?? $vat,
            'vat_rate_purchase' => $this->number($row, ['tva_achat'], "TVA d'achat") ?? $vat,
            'vat_category' => $vatGroup ?: null,
            'prices_include_vat' => $pricesTtc === null ? null : $this->parseBoolean($pricesTtc),
            'wholesale_price' => $wholesalePrice ?: null,
            'min_wholesale_qty' => $this->integer($this->number($row, ['qte_min_gros', 'min_gros'], 'Quantité minimum de gros')) ?: null,
            'min_stock' => $this->integer($this->number($row, ['stock_min', 'stock_minimum', 'seuil'], 'Stock minimum')),
            'unit' => $this->text($row, ['unite', 'unit', 'uom']),
            'supplier_id' => $supplier?->id,
        ], fn ($value) => $value !== null);

        if ($product) {
            $product->update($filled);
            $this->updatedCount++;
        } else {
            $this->products()->create($filled + [
                'company_id' => $this->companyId,
                'purchase_price' => 0,
                'vat_rate_sale' => 0,
                'vat_rate_purchase' => 0,
                'prices_include_vat' => true,
                'stock' => $this->integer($stock) ?? 0,
                'min_stock' => 0,
                'unit' => 'pièce',
            ]);
            $this->importedCount++;
        }

        if ($supplierName && ! $supplier) {
            $this->warnings[] = "Ligne {$rowNum} ({$name}) : fournisseur « {$supplierName} » introuvable. Le produit est enregistré sans fournisseur.";
        }
    }

    protected function products()
    {
        return Product::where('company_id', $this->companyId);
    }

    /** Deux lignes pour le même article : la seconde écraserait la première sans prévenir. */
    protected function rejectRepeatedLine(string $name, ?string $barcode, int $rowNum): void
    {
        $keys = array_filter(['Nom' => 'n:' . mb_strtolower($name), 'Code-barres' => $barcode ? 'b:' . $barcode : null]);

        foreach ($keys as $label => $key) {
            if (isset($this->seen[$key])) {
                throw new \InvalidArgumentException("{$label} déjà présent à la ligne {$this->seen[$key]} du fichier.");
            }
        }
        foreach ($keys as $key) {
            $this->seen[$key] = $rowNum;
        }
    }

    protected function skip(int $rowNum, Collection $row, string $reason): void
    {
        $name = $this->text($row, self::NAME_COLUMNS);
        $this->importErrors[] = "Ligne {$rowNum}" . ($name ? " ({$name})" : '') . " : {$reason}";
        $this->skippedCount++;
    }

    /** Un CSV est lu en texte : sinon « 1.500 » deviendrait 1,5 et un code-barres perdrait ses zéros. */
    public function bindValue(Cell $cell, $value)
    {
        if ($this->isCsv && is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * Normalise les clés de la ligne : minuscules, sans accents, underscores
     */
    protected function normalizeRow(Collection $row): Collection
    {
        $normalized = [];
        foreach ($row as $key => $value) {
            $normalizedKey = $this->normalizeKey((string)$key);
            $normalized[$normalizedKey] = $value;
            // Garder aussi la clé originale
            if ($normalizedKey !== $key) {
                $normalized[$key] = $value;
            }
        }
        return collect($normalized);
    }

    protected function normalizeKey(string $key): string
    {
        $key = mb_strtolower($key);
        $key = str_replace(
            ['é', 'è', 'ê', 'ë', 'à', 'â', 'ä', 'ù', 'û', 'ü', 'ô', 'ö', 'î', 'ï', 'ç'],
            ['e', 'e', 'e', 'e', 'a', 'a', 'a', 'u', 'u', 'u', 'o', 'o', 'i', 'i', 'c'],
            $key
        );
        $key = preg_replace('/[\s\-\.]+/', '_', $key);
        $key = preg_replace('/[^a-z0-9_]/', '', $key);
        return trim($key, '_');
    }

    public function chunkSize(): int
    {
        return 200;
    }

    public function getImportedCount(): int
    {
        return $this->importedCount;
    }

    public function getUpdatedCount(): int
    {
        return $this->updatedCount;
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }

    /** Lignes enregistrées, mais à vérifier. */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    public function getImportErrors(): array
    {
        return $this->importErrors;
    }

    /** Première case remplie parmi ces colonnes, ou null. */
    protected function text(Collection $row, array $columns): ?string
    {
        foreach ($columns as $column) {
            $value = trim((string) ($row[$column] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** Nombre lu dans ces colonnes, null si elles sont vides. */
    protected function number(Collection $row, array $columns, string $label): ?float
    {
        foreach ($columns as $column) {
            $value = $row[$column] ?? null;
            if ($value === null || trim((string) $value) === '') {
                continue;
            }

            $number = is_int($value) || is_float($value) ? (float) $value : self::parseNumber((string) $value);
            if ($number === null || $number < 0) {
                throw new \InvalidArgumentException("{$label} : « {$value} » n'est pas une valeur valide.");
            }

            return $number;
        }

        return null;
    }

    protected function integer(?float $value): ?int
    {
        return $value === null ? null : (int) round($value);
    }

    /**
     * Lit un nombre tapé à la main : « 1 500 F », « 1.500 » et « 1,500 » valent 1500,
     * « 1.500,50 » vaut 1500,5 et « 5,5 % » vaut 5,5. Null si ce n'est pas un nombre.
     */
    public static function parseNumber(string $value): ?float
    {
        $value = preg_replace('/(f\s?cfa|cfa|xof|xaf|f|%)\.?$/iu', '', trim($value));
        $value = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value);

        if (preg_match('/^-?[1-9]\d{0,2}([.,])\d{3}(\1\d{3})*$/', $value)) {
            $value = str_replace(['.', ','], '', $value);
        } elseif (str_contains($value, '.') && str_contains($value, ',')) {
            $thousands = strrpos($value, '.') > strrpos($value, ',') ? ',' : '.';
            $value = str_replace($thousands, '', $value);
        }

        $value = str_replace(',', '.', $value);

        return is_numeric($value) ? (float) $value : null;
    }

    protected function parseBoolean($value): bool
    {
        if (is_bool($value)) return $value;
        $value = mb_strtolower(trim((string)$value));
        return in_array($value, ['1', 'true', 'oui', 'yes', 'ttc', 'o']);
    }
}
