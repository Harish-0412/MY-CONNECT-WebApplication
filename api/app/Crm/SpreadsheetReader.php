<?php

namespace App\Crm;

use Illuminate\Validation\ValidationException;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

final class SpreadsheetReader
{
    private const FORMULA_PREFIXES = ['=', '@'];

    // Read a CSV or XLSX upload into rows of untrusted text. The file is private and is not stored.
    public function rows(string $path, string $format): array
    {
        $rows = match ($format) {
            'csv' => $this->csv($path),
            'xlsx' => $this->xlsx($path),
            default => throw ValidationException::withMessages(['file' => 'Upload a CSV or XLSX spreadsheet.']),
        };
        $this->rejectControlCharacters($rows);

        return $rows;
    }

    public function format(string $filename, ?string $mime): string
    {
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $byMime = ['text/csv' => 'csv', 'text/plain' => 'csv', 'application/csv' => 'csv',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx'];

        if ($extension === 'csv' || $extension === 'xlsx') {
            if ($mime !== null && ! in_array($mime, array_keys($byMime), true) && ! str_contains((string) $mime, $extension)) {
                throw ValidationException::withMessages(['file' => 'Upload a CSV or XLSX spreadsheet.']);
            }

            return $extension;
        }
        if ($mime !== null && isset($byMime[$mime])) {
            return $byMime[$mime];
        }

        throw ValidationException::withMessages(['file' => 'Upload a CSV or XLSX spreadsheet.']);
    }

    private function csv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('The upload could not be read.');
        }
        $first = (string) fgets($handle);
        rewind($handle);
        $delimiter = $this->delimiter($first);
        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($row === [null]) {
                $rows[] = [];

                continue;
            }
            $rows[] = array_map(fn ($value) => $this->clean((string) $value), $row);
        }
        fclose($handle);

        return $rows;
    }

    private function delimiter(string $line): string
    {
        $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];

        return (string) array_search(max($counts), $counts, true);
    }

    private function clean(string $value): string
    {
        $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;

        return trim(str_replace("\u{00A0}", ' ', $value));
    }

    private function xlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file' => 'The XLSX file is not readable. Save it again and upload it.']);
        }
        try {
            $shared = $this->sharedStrings($zip);
            $sheet = $this->firstSheet($zip);
            $xml = simplexml_load_string($sheet);
            if (! $xml instanceof SimpleXMLElement || ! isset($xml->sheetData)) {
                throw ValidationException::withMessages(['file' => 'The XLSX file has no readable worksheet.']);
            }
            $rows = [];
            $previous = 0;
            foreach ($xml->sheetData->row as $row) {
                $number = (int) ($row['r'] ?? $previous + 1);
                $previous = $number;
                while (count($rows) < $number - 1) {
                    $rows[] = [];
                }
                $cells = [];
                foreach ($row->c as $cell) {
                    if (isset($cell->f) && trim((string) $cell->f) !== '') {
                        throw ValidationException::withMessages([
                            'file' => 'Row '.$number.' contains a formula. Replace it with a value and upload the file again.',
                        ]);
                    }
                    $index = $this->columnIndex((string) ($cell['r'] ?? 'A1'));
                    $cells[$index] = $this->cellValue($cell, $shared);
                }
                if ($cells === []) {
                    $rows[] = [];

                    continue;
                }
                $width = max(array_keys($cells)) + 1;
                $line = [];
                for ($index = 0; $index < $width; $index++) {
                    $line[] = $this->clean((string) ($cells[$index] ?? ''));
                }
                $rows[] = $line;
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private function firstSheet(ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $relations = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook !== false && $relations !== false) {
            $book = simplexml_load_string($workbook);
            $rel = simplexml_load_string($relations);
            if ($book instanceof SimpleXMLElement && $rel instanceof SimpleXMLElement) {
                $book->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $book->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $sheet = $book->xpath('//m:sheets/m:sheet')[0] ?? null;
                $id = $sheet === null ? null : (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach ($rel->Relationship as $relationship) {
                    if ((string) $relationship['Id'] === $id) {
                        $target = ltrim((string) $relationship['Target'], '/');
                        $sheet = $zip->getFromName(str_starts_with($target, 'xl/') ? $target : 'xl/'.$target);
                        if ($sheet !== false) {
                            return $sheet;
                        }
                    }
                }
            }
        }
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($sheet === false) {
            throw ValidationException::withMessages(['file' => 'The XLSX file has no worksheet.']);
        }

        return $sheet;
    }

    private function sharedStrings(ZipArchive $zip): array
    {
        $raw = $zip->getFromName('xl/sharedStrings.xml');
        if ($raw === false) {
            return [];
        }
        $xml = simplexml_load_string($raw);
        if (! $xml instanceof SimpleXMLElement) {
            return [];
        }
        $strings = [];
        foreach ($xml->si as $item) {
            $text = '';
            if (isset($item->t)) {
                $text = (string) $item->t;
            } else {
                foreach ($item->r as $run) {
                    $text .= (string) $run->t;
                }
            }
            $strings[] = $text;
        }

        return $strings;
    }

    private function cellValue(SimpleXMLElement $cell, array $shared): string
    {
        $type = (string) ($cell['t'] ?? '');
        $value = isset($cell->v) ? (string) $cell->v : '';

        return match ($type) {
            's' => $shared[(int) $value] ?? '',
            'inlineStr' => (string) ($cell->is->t ?? ''),
            'b' => $value === '1' ? 'true' : 'false',
            default => $value,
        };
    }

    private function columnIndex(string $reference): int
    {
        preg_match('/^[A-Z]+/', strtoupper($reference), $matches);
        $letters = $matches[0] ?? 'A';
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private function rejectControlCharacters(array $rows): void
    {
        foreach ($rows as $index => $row) {
            foreach ($row as $value) {
                if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', (string) $value)) {
                    throw ValidationException::withMessages([
                        'file' => 'Row '.($index + 1).' contains control characters. Remove them and upload the file again.',
                    ]);
                }
            }
        }
    }
}
