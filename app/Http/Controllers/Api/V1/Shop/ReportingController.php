<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Report\ReportRequest;
use App\Http\Responses\ApiResponse;
use App\Jobs\GenerateReportExportJob;
use App\Models\ReportExport;
use App\Models\Shop;
use App\Services\Reporting\ReportDateRange;
use App\Services\Reporting\ReportingService;
use App\Services\Subscription\SubscriptionService;
use App\Services\Tenant\TenantContext;
use App\Support\CartMoney;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ReportingController extends Controller
{
    private const REPORTS = [
        'sales',
        'pos-sales',
        'online-sales',
        'expenses',
        'profit-loss',
        'products',
        'categories',
        'inventory',
        'customers',
        'payments',
        'daily-sales',
        'monthly-sales',
        'cashier-performance',
    ];

    public function __construct(
        private readonly ReportingService $reportingService,
        private readonly TenantContext $tenantContext,
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function show(ReportRequest $request, string $report): JsonResponse
    {
        $shop = $this->authorizeReports();
        $type = str_replace('-', '_', $report);
        $result = $this->reportingService->report($shop, $type, $request->validated());
        if ($result instanceof LengthAwarePaginator) {
            return ApiResponse::paginated(
                'Report retrieved successfully.',
                $result,
                fn ($row): array => $this->formatReportRow((array) $row),
            );
        }

        return ApiResponse::success('Report retrieved successfully.', $result);
    }

    public function profit(ReportRequest $request): JsonResponse
    {
        $shop = $this->authorizeReports();
        $result = $this->reportingService->report($shop, 'profit_loss', $request->validated());

        return ApiResponse::success('Profit and loss report retrieved successfully.', $result);
    }

    public function export(ReportRequest $request): JsonResponse
    {
        $shop = $this->authorizeReports();
        $attributes = $request->validated();
        if (! isset($attributes['report'], $attributes['format'])) {
            throw ValidationException::withMessages([
                'report' => ['A report name and export format are required.'],
                'format' => ['A report name and export format are required.'],
            ]);
        }

        $report = str_replace('-', '_', $attributes['report']);
        if (! in_array(str_replace('_', '-', $report), self::REPORTS, true)) {
            throw ValidationException::withMessages([
                'report' => ['This report cannot be exported.'],
            ]);
        }
        if (in_array($report, ['profit_loss', 'products', 'categories', 'customers', 'cashier_performance'], true)) {
            $this->subscriptions->assertFeature($shop, 'advanced_reports');
        }

        $range = ReportDateRange::fromFilters($attributes);
        $filters = [
            ...$attributes,
            ...$range->toArray(),
        ];
        unset($filters['report'], $filters['format']);
        $export = ReportExport::query()->create([
            'shop_id' => $shop->getKey(),
            'requested_by' => $request->user()->getKey(),
            'report' => $report,
            'format' => $attributes['format'],
            'status' => 'queued',
            'filters' => $filters,
        ]);
        GenerateReportExportJob::dispatch((int) $export->getKey())->afterCommit();

        return ApiResponse::success('Report export queued successfully.', [
            'export' => $this->exportData($export),
        ], status: 202);
    }

    public function exportStatus(int $export): JsonResponse
    {
        $shop = $this->authorizeReports();
        $reportExport = ReportExport::query()
            ->forShop((int) $shop->getKey())
            ->with('file')
            ->findOrFail($export);

        return ApiResponse::success('Report export status retrieved successfully.', [
            'export' => $this->exportData($reportExport),
        ]);
    }

    private function authorizeReports(): Shop
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('reports.view', $shop);

        return $shop;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function formatReportRow(array $row): array
    {
        foreach ([
            'subtotal',
            'discounts',
            'total',
            'amount',
            'spending',
            'net_sales',
            'revenue',
            'online_revenue',
            'pos_revenue',
        ] as $field) {
            if (isset($row[$field]) && is_numeric($row[$field])) {
                $row[$field] = CartMoney::fromCents(CartMoney::toCents((string) $row[$field]));
            }
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportData(ReportExport $export): array
    {
        return [
            'id' => $export->getKey(),
            'report' => str_replace('_', '-', $export->report),
            'format' => $export->format,
            'status' => $export->status,
            'filters' => $export->filters,
            'download_url' => $export->file_id ? '/api/v1/files/'.$export->file_id : null,
            'failure_reason' => $export->failure_reason,
            'created_at' => $export->created_at?->toISOString(),
            'completed_at' => $export->completed_at?->toISOString(),
        ];
    }
}
