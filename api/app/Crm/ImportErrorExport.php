<?php

namespace App\Crm;

use Symfony\Component\HttpFoundation\StreamedResponse;

final class ImportErrorExport
{
    private const GUARD = ["\t", "\r", '=', '+', '-', '@'];

    public function response(array $rows): StreamedResponse
    {
        return new StreamedResponse(function () use ($rows): void {
            $handle = fopen('php://output', 'wb');
            fputcsv($handle, ['row_number', 'status', 'message'], ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($handle, array_map(fn ($value) => $this->neutralize((string) $value), $row), ',', '"', '');
            }
            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="import-errors.csv"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function neutralize(string $value): string
    {
        if ($value !== '' && (in_array($value[0], self::GUARD, true) || preg_match('/^[\x00-\x1F]/', $value))) {
            return "'".$value;
        }

        return $value;
    }
}
