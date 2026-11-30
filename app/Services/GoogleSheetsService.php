<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use Google\Service\Sheets\ValueRange;
use Illuminate\Support\Facades\Cache;
use Revolution\Google\Sheets\Facades\Sheets;

class GoogleSheetsService
{
    public static function append(ApprovalRequest $request)
    {
        $spreadsheetId = config('google_sheets.spreadsheet_id');
        $sheetName = config('google_sheets.sheet_name', 'Лист1');

        if (! $spreadsheetId) {
            return;
        }

        $row = [
            $request->id,
            $request->created_at->format('Y-m-d H:i:s'),
            $request->project ? $request->project->name : 'N/A',
            $request->total_price ?? '',
            $request->currency ?? '',
            $request->applicant ? ($request->applicant->full_name ?? 'Unknown') : 'Unknown',
            $request->status,
            $request->pdf_url && ! $request->isManagementDocument()
                ? route('requests.protocol', $request->id)
                : '',
        ];

        $lock = 'google-sheets:'.hash('sha256', $spreadsheetId.'|'.$sheetName);
        Cache::lock($lock, 120)->block(5, function () use ($spreadsheetId, $sheetName, $row) {
            $sheet = Sheets::spreadsheet($spreadsheetId)->sheet($sheetName);
            $prefix = "'".str_replace("'", "''", $sheetName)."'!";
            $ids = $sheet->range($prefix.'A:A')->valueRenderOption('UNFORMATTED_VALUE')->all();
            $matches = array_keys(array_filter($ids, fn (array $cells) => (string) ($cells[0] ?? '') === (string) $row[0]));
            if (count($matches) > 1) {
                throw new \RuntimeException('Google Sheets has duplicate rows for request '.$row[0]);
            }
            if ($matches === []) {
                $sheet->range($prefix.'A:H')->append([$row]);

                return;
            }

            $rowNumber = $matches[0] + 1;
            $range = $prefix."A{$rowNumber}:H{$rowNumber}";
            $sheet->getService()->spreadsheets_values->update(
                $spreadsheetId, $range, new ValueRange(['values' => [$row]]), ['valueInputOption' => 'RAW'],
            );
        });
    }
}
