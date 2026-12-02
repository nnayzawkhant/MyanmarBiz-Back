<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuditService
{
    public function __construct(private readonly Request $request) {}

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function record(
        string $action,
        string $module,
        ?Model $entity = null,
        ?User $actor = null,
        ?Shop $shop = null,
        ?array $oldValues = null,
        ?array $newValues = null,
    ): AuditLog {
        $actor ??= Auth::user();
        $shopId = $shop?->getKey() ?? ($entity !== null && isset($entity->shop_id)
            ? (int) $entity->shop_id
            : null);

        return AuditLog::query()->create([
            'user_id' => $actor?->getKey(),
            'shop_id' => $shopId,
            'action' => $action,
            'module' => $module,
            'entity_type' => $entity?->getMorphClass(),
            'entity_id' => $entity?->getKey(),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => $this->request->ip(),
            'user_agent' => $this->request->userAgent(),
        ]);
    }
}
