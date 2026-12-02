<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

class AuditLogPolicy
{
    public function viewAuditLogs(User $user, Shop $shop): bool
    {
        return app(AuthorizationService::class)->isShopMember($user, $shop)
            && $user->hasPermission('shop.audit-logs.view', $shop);
    }
}
