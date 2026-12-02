<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AuditLogController extends Controller
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function shopIndex(Request $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('shopAuditLogs.view', $shop);

        return $this->respondWithAuditLogs($request, $this->filteredQuery($request)->where('shop_id', $shop->getKey()));
    }

    public function platformIndex(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->hasRole('platform-owner')
                && $request->user()->hasPermission('platform.audit-logs.view'),
            403,
        );

        return $this->respondWithAuditLogs($request, $this->filteredQuery($request));
    }

    private function filteredQuery(Request $request): Builder
    {
        return AuditLog::query()
            ->with(['user:id,name,email', 'shop:id,name'])
            ->when($request->query('module'), fn ($query, $module) => $query->where('module', $module))
            ->when($request->query('action'), fn ($query, $action) => $query->where('action', $action))
            ->when($request->query('user_id'), fn ($query, $userId) => $query->where('user_id', $userId))
            ->when($request->query('from'), fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($request->query('to'), fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->latest('id');
    }

    private function respondWithAuditLogs(Request $request, Builder $query): JsonResponse
    {
        $logs = $query->paginate(min(max((int) $request->query('per_page', 20), 1), 100));

        return ApiResponse::paginated(
            'Audit logs retrieved successfully.',
            $logs,
            static fn (AuditLog $log): array => [
                'id' => $log->getKey(),
                'user' => $log->user === null ? null : [
                    'id' => $log->user->getKey(),
                    'name' => $log->user->name,
                    'email' => $log->user->email,
                ],
                'shop' => $log->shop === null ? null : [
                    'id' => $log->shop->getKey(),
                    'name' => $log->shop->name,
                ],
                'action' => $log->action,
                'module' => $log->module,
                'entity_type' => $log->entity_type,
                'entity_id' => $log->entity_id,
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'ip_address' => $log->ip_address,
                'user_agent' => $log->user_agent,
                'timestamp' => $log->created_at?->toISOString(),
            ],
        );
    }
}
