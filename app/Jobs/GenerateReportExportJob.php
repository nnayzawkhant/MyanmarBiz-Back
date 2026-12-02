<?php

namespace App\Jobs;

use App\Models\ReportExport;
use App\Services\Reporting\ReportExportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateReportExportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $reportExportId) {}

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(ReportExportService $service): void
    {
        $export = ReportExport::query()->findOrFail($this->reportExportId);
        if ($export->status === 'ready') {
            return;
        }
        $service->generate($export);
    }

    public function failed(?Throwable $exception): void
    {
        ReportExport::query()
            ->whereKey($this->reportExportId)
            ->update([
                'status' => 'failed',
                'failure_reason' => $exception?->getMessage() ?? 'The report export failed.',
            ]);
    }
}
