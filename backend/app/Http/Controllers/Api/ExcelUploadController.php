<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ExcelUploadController extends Controller
{
    /**
     * Real, working first step of the Excel import page: accept an
     * uploaded file, actually parse it, and return a factual summary
     * (sheets, row/column counts, header guess, sample rows). This is
     * deliberately scoped to analysis only -- no AI column mapping and no
     * database write yet, since the mapping/matching engine itself is a
     * separate, not-yet-built milestone. The "conversation" messages
     * returned here are generated from real parsed facts, not simulated.
     */
    public function upload(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv'],
        ]);

        $file = $request->file('file');
        $path = $file->store('excel-uploads');
        $fullPath = Storage::disk('local')->path($path);

        $spreadsheet = IOFactory::load($fullPath);
        $sheets = [];
        foreach ($spreadsheet->getSheetNames() as $sheetName) {
            $sheet = $spreadsheet->getSheetByName($sheetName);
            $highestRow = $sheet->getHighestDataRow();
            $highestCol = $sheet->getHighestDataColumn();

            $headerRowIndex = $this->guessHeaderRow($sheet, $highestRow, $highestCol);
            $headers = $this->readRow($sheet, $headerRowIndex, $highestCol);
            $sampleRows = [];
            for ($r = $headerRowIndex + 1; $r <= min($headerRowIndex + 5, $highestRow); $r++) {
                $sampleRows[] = $this->readRow($sheet, $r, $highestCol);
            }

            $sheets[] = [
                'name' => $sheetName,
                'row_count' => $highestRow,
                'column_count' => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestCol),
                'header_row' => $headerRowIndex,
                'headers' => $headers,
                'sample_rows' => $sampleRows,
            ];
        }

        [$message, $messageKey, $messageParams] = $this->buildSummaryMessage($file->getClientOriginalName(), $sheets);

        return response()->json([
            'file_name' => $file->getClientOriginalName(),
            'stored_path' => $path,
            'sheets' => $sheets,
            'message' => $message,
            'message_key' => $messageKey,
            'message_params' => $messageParams,
        ]);
    }

    private function guessHeaderRow($sheet, int $highestRow, string $highestCol): int
    {
        $maxScan = min(10, $highestRow);
        for ($r = 1; $r <= $maxScan; $r++) {
            $row = $this->readRow($sheet, $r, $highestCol);
            $nonEmpty = array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== '');
            if (count($nonEmpty) >= 3) {
                return $r;
            }
        }
        return 1;
    }

    private function readRow($sheet, int $rowIndex, string $highestCol): array
    {
        $values = [];
        $highestColIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestCol);
        for ($c = 1; $c <= $highestColIndex; $c++) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
            $values[] = $sheet->getCell("{$col}{$rowIndex}")->getFormattedValue();
        }
        return $values;
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>} */
    private function buildSummaryMessage(string $fileName, array $sheets): array
    {
        $firstSheet = $sheets[0] ?? null;
        if (! $firstSheet) {
            return [
                "لم أتمكن من قراءة أي ورقة داخل الملف {$fileName}.",
                'excel.no_sheets_found',
                ['fileName' => $fileName],
            ];
        }

        $headerCount = count(array_filter($firstSheet['headers'], fn ($v) => $v !== null && $v !== ''));
        $params = [
            'fileName' => $fileName,
            'sheetCount' => count($sheets),
            'firstSheetName' => $firstSheet['name'],
            'rowCount' => $firstSheet['row_count'],
            'columnCount' => $firstSheet['column_count'],
            'headerRow' => $firstSheet['header_row'],
            'headerCount' => $headerCount,
        ];

        $message = sprintf(
            'قرأت الملف "%s": وجدت %d ورقة، الورقة الأولى "%s" فيها %d صف و%d عموداً (الترويسة في الصف %d، %d عموداً بأسماء). '
            . 'اختر النظام الهدف — يمكن تحديد الجدول تلقائياً بالمطابقة أو اختياره يدوياً.',
            $params['fileName'],
            $params['sheetCount'],
            $params['firstSheetName'],
            $params['rowCount'],
            $params['columnCount'],
            $params['headerRow'],
            $params['headerCount']
        );

        return [$message, 'excel.upload_summary', $params];
    }
}
