<?php

namespace App\Crm;

use DOMDocument;
use DOMElement;
use Generator;
use ZipArchive;

final class ImportTable
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    private const MAX_ROWS = 1000;

    private const MAX_COLUMNS = 128;

    /** Yield sheet/CSV record numbers, cell values and whether the record contains a formula. */
    public function rows(string $content, string $format): Generator
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new ImportFormatException('The file exceeds 2 MiB.');
        }
        $rows = $format === 'csv' ? $this->csv($content) : $this->xlsx($content);
        $count = 0;
        foreach ($rows as $number => [$cells, $formula]) {
            if (count($cells) > self::MAX_COLUMNS || ++$count > self::MAX_ROWS + 1) {
                throw new ImportFormatException('Use at most 128 columns and 1,000 data rows.');
            }
            foreach ($cells as $cell) {
                if (! mb_check_encoding($cell, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $cell) || strlen($cell) > 8192) {
                    throw new ImportFormatException('Cells must contain UTF-8 text and fit within 8 KiB.');
                }
            }
            yield $number => [$cells, $formula];
        }
    }

    private function csv(string $content): Generator
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        $cell = '(?:"(?:[^"]++|"")*"|[^",\r\n]*)';
        for ($number = 1, $offset = 0; $offset < strlen($content); $number++) {
            if (! preg_match('/\G('.$cell.'(?:,'.$cell.')*)(?:\r\n|\n|\r|\z)/', $content, $match, 0, $offset)) {
                throw new ImportFormatException('Use a UTF-8 comma-separated file with correctly quoted cells.');
            }
            $offset += strlen($match[0]);
            yield $number => [array_map(fn ($value) => $value ?? '', str_getcsv($match[1], ',', '"', '')), false];
        }
    }

    private function xlsx(string $content): Generator
    {
        $temporary = tmpfile();
        fwrite($temporary, $content);
        $archive = new ZipArchive;
        try {
            if ($archive->open(stream_get_meta_data($temporary)['uri'], ZipArchive::RDONLY) !== true) {
                throw new ImportFormatException('Select a valid XLSX workbook.');
            }
            try {
                $this->checkArchive($archive);
                $contentTypes = $this->xml($archive, '[Content_Types].xml')->getElementsByTagNameNS('*', 'Override');
                $validWorkbook = false;
                foreach ($contentTypes as $type) {
                    $validWorkbook = $validWorkbook || ($type->getAttribute('PartName') === '/xl/workbook.xml'
                        && $type->getAttribute('ContentType') === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml');
                }
                if (! $validWorkbook) {
                    throw new ImportFormatException('Select an XLSX spreadsheet workbook without macros.');
                }
                $workbook = $this->xml($archive, 'xl/workbook.xml');
                $sheets = $workbook->getElementsByTagNameNS('*', 'sheet');
                if ($sheets->length !== 1) {
                    throw new ImportFormatException('Import an XLSX workbook with one worksheet.');
                }
                $relationship = null;
                foreach ($sheets->item(0)->attributes as $attribute) {
                    if ($attribute->localName === 'id') {
                        $relationship = $attribute->value;
                    }
                }
                $path = null;
                foreach ($this->xml($archive, 'xl/_rels/workbook.xml.rels')->getElementsByTagNameNS('*', 'Relationship') as $link) {
                    if ($relationship !== null && $link->getAttribute('Id') === $relationship
                        && $link->getAttribute('TargetMode') !== 'External' && str_ends_with($link->getAttribute('Type'), '/worksheet')) {
                        $target = $link->getAttribute('Target');
                        $path = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
                        break;
                    }
                }
                if ($path === null || ! preg_match('~^xl/worksheets/[a-zA-Z0-9_-]+\.xml$~D', $path)) {
                    throw new ImportFormatException('The XLSX worksheet could not be read.');
                }
                $strings = [];
                if ($archive->locateName('xl/sharedStrings.xml') !== false) {
                    foreach ($this->xml($archive, 'xl/sharedStrings.xml')->getElementsByTagNameNS('*', 'si') as $string) {
                        $strings[] = $this->text($string);
                    }
                }
                yield from $this->sheet($this->xml($archive, $path), $strings);
            } finally {
                $archive->close();
            }
        } finally {
            fclose($temporary);
        }
    }

    private function checkArchive(ZipArchive $archive): void
    {
        $expanded = 0;
        if ($archive->numFiles > 128) {
            throw new ImportFormatException('The XLSX workbook contains too many parts.');
        }
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $part = $archive->statIndex($index);
            $expanded += $part['size'];
            if ($expanded > 8 * 1024 * 1024 || ($part['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_NONE
                || preg_match('~(?:^|/)vbaProject\.bin$~i', $part['name'])) {
                throw new ImportFormatException('Use an unencrypted XLSX workbook without macros, under 8 MiB when expanded.');
            }
        }
    }

    private function xml(ZipArchive $archive, string $path): DOMDocument
    {
        $content = $archive->getFromName($path);
        $xml = new DOMDocument;
        if ($content === false || ! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")
            || preg_match('/<!DOCTYPE|<!ENTITY/i', $content)
            || ! @$xml->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new ImportFormatException('An XLSX workbook part is missing or invalid.');
        }

        return $xml;
    }

    private function sheet(DOMDocument $sheet, array $strings): Generator
    {
        $last = 0;
        $data = $sheet->getElementsByTagNameNS('*', 'sheetData')->item(0);
        foreach ($data?->getElementsByTagNameNS('*', 'row') ?? [] as $row) {
            $number = (int) ($row->getAttribute('r') ?: $last + 1);
            if ($number <= $last || $number > 1048576) {
                throw new ImportFormatException('The XLSX row numbers are invalid.');
            }
            $last = $number;
            $cells = [];
            $formula = false;
            $previous = -1;
            foreach ($row->getElementsByTagNameNS('*', 'c') as $cell) {
                $index = $previous + 1;
                $address = $cell->getAttribute('r');
                if ($address !== '') {
                    if (! preg_match('/^([A-Z]{1,3})([1-9][0-9]*)$/D', $address, $match) || (int) $match[2] !== $number) {
                        throw new ImportFormatException('An XLSX cell address is invalid.');
                    }
                    $index = 0;
                    foreach (str_split($match[1]) as $letter) {
                        $index = $index * 26 + ord($letter) - 64;
                    }
                    $index--;
                }
                if ($index <= $previous || $index >= self::MAX_COLUMNS) {
                    throw new ImportFormatException('Use at most 128 columns in order.');
                }
                $previous = $index;
                $formula = $formula || $cell->getElementsByTagNameNS('*', 'f')->length > 0;
                $value = $cell->getElementsByTagNameNS('*', 'v')->item(0)?->textContent ?? '';
                $value = match ($cell->getAttribute('t')) {
                    'inlineStr' => $this->text($cell),
                    's' => $strings[$value] ?? throw new ImportFormatException('An XLSX shared string is missing.'),
                    'b' => $value === '1' ? 'true' : 'false',
                    default => $value,
                };
                $cells = array_pad($cells, $index, '');
                $cells[] = $value;
            }
            yield $number => [$cells, $formula];
        }
    }

    private function text(DOMElement $element): string
    {
        $value = '';
        foreach ($element->getElementsByTagNameNS('*', 't') as $text) {
            if ($text->parentNode?->localName !== 'rPh') {
                $value .= $text->textContent;
            }
        }

        return $value;
    }
}
