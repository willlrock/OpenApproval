<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class TabularFileReader
{
    public function rows(string $path, string $name, int $limit, string $lang = 'ru'): array
    {
        if (! is_file($path) || filesize($path) > 20 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => __('bot.table_bad_file', [], $lang)]);
        }
        $type = \App\Imports\ApprovalItemsImport::readerType($name);
        if ($type === \Maatwebsite\Excel\Excel::CSV) {
            return $this->csv($path, $limit, $lang);
        }
        /** @var \PhpOffice\PhpSpreadsheet\Reader\Xlsx|\PhpOffice\PhpSpreadsheet\Reader\Xls|\PhpOffice\PhpSpreadsheet\Reader\Ods $reader */
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader($type);
        $info = $reader->listWorksheetInfo($path);
        if (($info[0]['totalRows'] ?? 0) > $limit + 1) {
            throw ValidationException::withMessages(['file' => __('bot.table_limit', ['limit' => $limit], $lang)]);
        }
        if (($info[0]['totalColumns'] ?? 0) > 50) {
            throw ValidationException::withMessages(['file' => __('bot.table_columns', [], $lang)]);
        }
        if (isset($info[0]['worksheetName'])) {
            $reader->setLoadSheetsOnly($info[0]['worksheetName']);
        }
        $reader->setReadFilter(new class($limit) implements IReadFilter
        {
            public function __construct(private int $limit) {}

            public function readCell($columnAddress, $row, $worksheetName = '')
            {
                return $row <= $this->limit + 1 && \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) <= 50;
            }
        });
        $book = $reader->load($path);
        try {
            $sheet = $book->getSheet(0);
            $headers = [];
            $rows = [];
            $columns = min(50, \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
            for ($r = 1; $r <= min($limit + 1, $sheet->getHighestDataRow()); $r++) {
                $values = [];
                $uncertainInn = false;
                for ($c = 1; $c <= $columns; $c++) {
                    $cell = $sheet->getCell([$c, $r]);
                    $value = $cell->getValue(); // Never evaluate formulas from an uploaded workbook.
                    if ($r > 1 && in_array($headers[$c - 1] ?? '', ['inn', 'инн'], true) && is_numeric($value) && ! is_string($value)) {
                        $uncertainInn = $uncertainInn || abs((float) $value) >= 1e15;
                        $value = NumberFormat::toFormattedString($value, $cell->getStyle()->getNumberFormat()->getFormatCode());
                    }
                    $values[] = $value;
                }
                if ($r === 1) {
                    $headers = $this->headers($values, $lang);
                } elseif (array_filter($values, fn ($value) => $value !== null && trim((string) $value) !== '')) {
                    $rows[] = $this->combine($headers, $values, $r) + ['_uncertain_inn' => $uncertainInn];
                }
            }

            return $rows;
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function csv(string $path, int $limit, string $lang): array
    {
        $text = file_get_contents($path);
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1251');
        }
        $first = strtok(ltrim($text, "\xEF\xBB\xBF"), "\r\n") ?: '';
        $delimiter = ',';
        $count = 0;
        foreach ([',', ';', "\t"] as $candidate) {
            $fields = count(str_getcsv($first, $candidate, '"', ''));
            if ($fields > $count) {
                $count = $fields;
                $delimiter = $candidate;
            }
        }
        $stream = fopen('php://temp', 'w+');
        try {
            fwrite($stream, $text);
            rewind($stream);
            $headers = $this->headers(fgetcsv($stream, 0, $delimiter, '"', '') ?: [], $lang);
            $rows = [];
            $number = 1;
            while (($values = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                $number++;
                if ($number > $limit + 1) {
                    throw ValidationException::withMessages(['file' => __('bot.table_limit', ['limit' => $limit], $lang)]);
                }
                if (array_filter($values, fn ($value) => $value !== null && trim($value) !== '')) {
                    $rows[] = $this->combine($headers, $values, $number);
                }
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    private function headers(array $headers, string $lang): array
    {
        if (count($headers) > 50) {
            throw ValidationException::withMessages(['file' => __('bot.table_columns', [], $lang)]);
        }
        $headers = array_map(fn ($value) => mb_strtolower(trim(preg_replace('/^\x{FEFF}/u', '', (string) $value))), $headers);
        $filled = array_filter($headers, fn ($value) => $value !== '');
        if (count($filled) !== count(array_unique($filled))) {
            throw ValidationException::withMessages(['file' => __('bot.table_duplicate_header', [], $lang)]);
        }

        return $headers;
    }

    private function combine(array $headers, array $values, int $row): array
    {
        $result = ['_row' => $row];
        foreach ($headers as $index => $header) {
            if ($header !== '' && ! str_starts_with($header, '_')) {
                $result[$header] = $values[$index] ?? null;
            }
        }

        return $result;
    }
}
