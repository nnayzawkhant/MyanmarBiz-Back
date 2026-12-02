<?php

namespace App\Services\Tenant;

use App\Enums\ShopMemberStatus;
use App\Models\Shop;
use App\Models\User;
use App\Services\Domain\DomainResolver;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TenantResolver
{
    public function __construct(private readonly DomainResolver $domainResolver) {}

    public function resolve(Request $request): ?Shop
    {
        $resolution = $this->domainResolver->resolve($request);
        if ($resolution['type'] === 'shop') {
            return $resolution['shop'];
        }

        $user = $request->user();
        $allowSingleMembership = match ($resolution['type']) {
            'development' => config('tenancy.allow_localhost_single_shop'),
            'platform' => config('tenancy.allow_platform_single_shop'),
            default => false,
        };

        if (! $allowSingleMembership || ! $user instanceof User) {
            return null;
        }

        $shops = Shop::query()
            ->whereHas('members', fn ($query) => $query
                ->where('user_id', $user->getKey())
                ->where('status', ShopMemberStatus::Active->value))
            ->orderBy('id')
            ->limit(2)
            ->get();

        if ($shops->count() > 1) {
            throw new ConflictHttpException('Tenant context is ambiguous; use the shop domain.');
        }

        return $shops->first();
    }
}
