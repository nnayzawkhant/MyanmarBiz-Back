<?php

namespace App\Services\Reporting;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Models\ReportExport;
use App\Models\Shop;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\File\PDFService;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class ReportExportService
{
    public function __construct(
        private readonly ReportingService $reportingService,
        private readonly PDFService $pdfService,
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function generate(ReportExport $export): void
    {
        $export->forceFill(['status' => 'processing', 'failure_reason' => null])->save();
        $shop = Shop::query()->findOrFail($export->shop_id);
        $requester = User::query()->findOrFail($export->requested_by);
        $filters = $export->filters;

        if ($export->report === 'profit_loss' || $export->report === 'sales') {
            $data = $this->reportingService->report($shop, $export->report, $filters);
            $rows = $this->summaryRows($data);
        } else {
            $query = $this->reportingService->exportQuery($shop, $export->report, $filters);
            $rows = $this->queryRows($query);
        }

        if ($export->format === 'pdf') {
            $pdfRows = [];
            foreach ($rows as $row) {
                if (count($pdfRows) >= 5000) {
                    throw new RuntimeException('PDF exports are limited to 5,000 rows. Use CSV or XLSX for larger reports.');
                }
                $pdfRows[] = $row;
            }
            $contents = $this->pdfService->render('report', [
                'title' => Str::headline($export->report),
                'period' => ($filters['from_date'] ?? '').' - '.($filters['to_date'] ?? ''),
                'rows' => $this->pdfRows($pdfRows),
            ]);
            $extension = 'pdf';
            $mime = 'application/pdf';
            $this->saveContents($export, $requester, $contents, $extension, $mime);

            return;
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'mb-report-');
        if ($tempPath === false) {
            throw new RuntimeException('Unable to allocate a temporary report file.');
        }
        try {
            if ($export->format === 'csv') {
                $this->writeCsv($tempPath, $rows);
                $extension = 'csv';
                $mime = 'text/csv; charset=UTF-8';
            } else {
                $this->writeXlsx($tempPath, $rows, Str::headline($export->report));
                $extension = 'xlsx';
                $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            }
            $this->saveFile($export, $requester, $tempPath, $extension, $mime);
        } finally {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     */
    private function writeCsv(string $path, iterable $rows): void
    {
        $handle = fopen($path, 'wb');
        if (! is_resource($handle)) {
            throw new RuntimeException('Unable to open the report CSV temporary file.');
        }
        try {
            $headerWritten = false;
            foreach ($rows as $row) {
                if (! $headerWritten) {
                    fputcsv($handle, array_keys($row));
                    $headerWritten = true;
                }
                fputcsv($handle, array_map($this->safeCell(...), array_values($row)));
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     */
    private function writeXlsx(string $path, iterable $rows, string $title): void
    {
        $sheetPath = tempnam(sys_get_temp_dir(), 'mb-sheet-');
        if ($sheetPath === false) {
            throw new RuntimeException('Unable to allocate a temporary spreadsheet file.');
        }
        $sheet = fopen($sheetPath, 'wb');
        if (! is_resource($sheet)) {
            unlink($sheetPath);

            throw new RuntimeException('Unable to open the spreadsheet worksheet file.');
        }
        $zip = new ZipArchive;
        try {
            fwrite($sheet, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
            $rowNumber = 1;
            foreach ($rows as $row) {
                if ($rowNumber === 1) {
                    $row = array_combine(array_keys($row), array_keys($row));
                }
                fwrite($sheet, '<row r="'.$rowNumber.'">');
                $columnNumber = 0;
                foreach (array_values($row) as $value) {
                    $cellReference = $this->columnName(++$columnNumber).$rowNumber;
                    $value = $this->safeCell($value);
                    if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
                        fwrite($sheet, '<c r="'.$cellReference.'"><v>'.htmlspecialchars((string) $value, ENT_XML1).'</v></c>');
                    } else {
                        fwrite($sheet, '<c r="'.$cellReference.'" t="inlineStr"><is><t xml:space="preserve">'
                            .htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                            .'</t></is></c>');
                    }
                }
                fwrite($sheet, '</row>');
                $rowNumber++;
            }
            fwrite($sheet, '</sheetData></worksheet>');
            fclose($sheet);
            $sheet = null;
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to create the XLSX archive.');
            }
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'</Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                .'</Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
                .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets><sheet name="'.htmlspecialchars(Str::limit($title, 31, ''), ENT_XML1 | ENT_QUOTES, 'UTF-8').'" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'</Relationships>');
            if (! $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml') || ! $zip->close()) {
                throw new RuntimeException('Unable to finalize the XLSX archive.');
            }
        } finally {
            if (is_resource($sheet)) {
                fclose($sheet);
            }
            if (is_file($sheetPath)) {
                unlink($sheetPath);
            }
        }
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     * @return \Generator<int, array<string, mixed>>
     */
    private function queryRows(Builder $query): \Generator
    {
        foreach ($query->cursor() as $row) {
            yield (array) $row;
        }
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return \Generator<int, array<string, mixed>>
     */
    private function summaryRows(array $summary): \Generator
    {
        foreach ($summary as $key => $value) {
            if (is_array($value)) {
                foreach ($value as $subKey => $subValue) {
                    yield ['metric' => $key.'.'.$subKey, 'value' => is_scalar($subValue) || $subValue === null ? $subValue : json_encode($subValue)];
                }
            } else {
                yield ['metric' => $key, 'value' => is_scalar($value) || $value === null ? $value : json_encode($value)];
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<int, mixed>>
     */
    private function pdfRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $header = array_keys($rows[0]);
        $result = [$header];
        foreach ($rows as $row) {
            $result[] = array_values($row);
        }

        return $result;
    }

    private function saveContents(
        ReportExport $export,
        User $requester,
        string $contents,
        string $extension,
        string $mime,
    ): void {
        $path = tempnam(sys_get_temp_dir(), 'mb-report-pdf-');
        if ($path === false || file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Unable to stage the generated report.');
        }
        try {
            $this->saveFile($export, $requester, $path, $extension, $mime);
        } finally {
            unlink($path);
        }
    }

    private function saveFile(
        ReportExport $export,
        User $requester,
        string $localPath,
        string $extension,
        string $mime,
    ): void {
        $shop = Shop::query()->findOrFail($export->shop_id);
        $this->subscriptions->assertLimit($shop, 'storage_limit', (int) filesize($localPath));
        $uuid = (string) Str::uuid();
        $disk = config('file-management.private_disk');
        $path = "shops/{$export->shop_id}/reports/{$uuid}/{$uuid}.{$extension}";
        $stream = fopen($localPath, 'rb');
        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to read the generated report file.');
        }
        try {
            if (! Storage::disk($disk)->writeStream($path, $stream)) {
                throw new RuntimeException('Unable to store the generated report file.');
            }
        } finally {
            fclose($stream);
        }

        try {
            DB::transaction(function () use ($export, $requester, $uuid, $disk, $path, $extension, $mime, $localPath): void {
                $file = StoredFile::query()->create([
                    'uuid' => $uuid,
                    'shop_id' => $export->shop_id,
                    'uploaded_by' => $requester->getKey(),
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => $export->report.'-report.'.$extension,
                    'filename' => "{$uuid}.{$extension}",
                    'mime_type' => $mime,
                    'extension' => $extension,
                    'size' => filesize($localPath),
                    'visibility' => FileVisibility::Private,
                    'category' => FileCategory::Report,
                    'metadata' => ['status' => 'ready', 'report_export_id' => $export->getKey()],
                ]);
                ReportExport::query()
                    ->where('shop_id', $export->shop_id)
                    ->whereKey($export->getKey())
                    ->update([
                        'file_id' => $file->getKey(),
                        'status' => 'ready',
                        'completed_at' => now(),
                    ]);
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($path);

            throw $exception;
        }
    }

    private function safeCell(mixed $value): mixed
    {
        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
        }

        if (is_string($value) && ! is_numeric($value) && preg_match('/\A[=\-+@]/', $value)) {
            return "'".$value;
        }

        return $value;
    }

    private function columnName(int $number): string
    {
        $name = '';
        while ($number > 0) {
            $number--;
            $name = chr(65 + ($number % 26)).$name;
            $number = intdiv($number, 26);
        }

        return $name;
    }
}
