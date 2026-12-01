<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CsvExporter
{
    public function sanitizeCell(mixed $value): string
    {
        $cell = match (true) {
            $value === null => '',
            is_string($value), is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? '1' : '',
            $value instanceof Stringable => (string) $value,
            default => throw new InvalidArgumentException('CSV cells must be scalar or stringable.'),
        };

        return preg_match('/^[=+\-@]/', $cell) === 1 ? "'".$cell : $cell;
    }

    /**
     * @param  array<int, mixed>  $headers
     * @param  iterable<iterable<mixed>>  $rows
     */
    public function download(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $filename) !== 1) {
            throw new InvalidArgumentException('CSV filename must be a simple ASCII filename.');
        }

        $response = response()->streamDownload(function () use ($headers, $rows): void {
            $stream = fopen('php://output', 'wb');

            if ($stream === false) {
                throw new RuntimeException('Unable to open the CSV output stream.');
            }

            try {
                if (fwrite($stream, "\xEF\xBB\xBF") !== 3) {
                    throw new RuntimeException('Unable to write the CSV byte-order mark.');
                }

                $this->writeRow($stream, $headers);

                foreach ($rows as $row) {
                    $this->writeRow($stream, $row);
                }
            } finally {
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);

        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');

        return $response;
    }

    /**
     * @param  resource  $stream
     * @param  iterable<mixed>  $cells
     */
    private function writeRow($stream, iterable $cells): void
    {
        $sanitizedCells = [];

        foreach ($cells as $cell) {
            $sanitizedCells[] = $this->sanitizeCell($cell);
        }

        if (fputcsv($stream, $sanitizedCells, ',', '"', '') === false) {
            throw new RuntimeException('Unable to write a CSV row.');
        }
    }
}
