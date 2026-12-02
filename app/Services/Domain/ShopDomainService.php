<?php

namespace App\Services\Domain;

use App\Enums\ShopDomainStatus;
use App\Enums\ShopDomainType;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Services\Audit\AuditService;
use App\Services\Tenant\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ShopDomainService
{
    public function __construct(
        private readonly DomainResolver $resolver,
        private readonly DomainProofChecker $proofChecker,
        private readonly TenantContext $tenantContext,
        private readonly AuditService $audit,
    ) {}

    /**
     * @return Collection<int, ShopDomain>
     */
    public function currentShopDomains(): Collection
    {
        return $this->tenantContext->currentShop()->domains()->orderByDesc('is_primary')->orderBy('domain')->get();
    }

    /**
     * @return array{domain: ShopDomain, token: string}
     */
    public function submitCustomDomain(string $domain): array
    {
        $shop = $this->tenantContext->currentShop();
        $normalized = $this->resolver->normalizeSubmittedDomain($domain, ShopDomainType::Custom->value);
        $this->ensureDomainIsAvailable($normalized);

        $token = bin2hex(random_bytes(32));
        try {
            $shopDomain = $shop->domains()->create([
                'domain' => $normalized,
                'type' => ShopDomainType::Custom,
                'is_primary' => false,
                'status' => ShopDomainStatus::Pending,
                'verification_token' => hash('sha256', $token),
            ]);
        } catch (QueryException $exception) {
            if (! ShopDomain::query()->where('domain', $normalized)->exists()) {
                throw $exception;
            }

            throw ValidationException::withMessages(['domain' => ['This domain is already registered.']]);
        }

        return ['domain' => $shopDomain, 'token' => $token];
    }

    public function verify(ShopDomain $domain, string $token): ShopDomain
    {
        if (! $domain->verification_token || ! hash_equals($domain->verification_token, hash('sha256', $token))) {
            throw ValidationException::withMessages(['token' => ['The verification token is invalid.']]);
        }

        DB::transaction(function () use ($domain): void {
            $lockedDomain = ShopDomain::query()->whereKey($domain->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($lockedDomain->status, [ShopDomainStatus::Pending, ShopDomainStatus::VerificationRequired], true)) {
                throw new ConflictHttpException('This domain is not awaiting verification.');
            }

            $lockedDomain->update(['status' => ShopDomainStatus::VerificationRequired]);
        });

        if (! $this->proofChecker->hasVerificationRecord($domain->domain, $token)) {
            return $domain->refresh();
        }

        return DB::transaction(function () use ($domain): ShopDomain {
            $lockedDomain = ShopDomain::query()->whereKey($domain->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedDomain->status !== ShopDomainStatus::VerificationRequired) {
                throw new ConflictHttpException('The domain status changed during verification.');
            }

            $lockedDomain->update([
                'status' => ShopDomainStatus::Verified,
                'verified_at' => now(),
            ]);

            return $lockedDomain->refresh();
        });
    }

    /**
     * @return Collection<int, ShopDomain>
     */
    public function platformDomains(
        ?string $status = null,
        int $perPage = 20,
        string $sort = '-created_at',
    ): LengthAwarePaginator {
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');

        return ShopDomain::query()
            ->when($status, fn ($query) => $query->where('status', $status))
            ->with('shop')
            ->orderBy($column, $direction)
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function provisionSubdomain(Shop $shop, string $label, bool $isPrimary = false): ShopDomain
    {
        $domain = $label.'.'.config('tenancy.platform_domain');
        $normalized = $this->resolver->normalizeSubmittedDomain($domain, ShopDomainType::Subdomain->value);
        $this->ensureDomainIsAvailable($normalized);

        try {
            return DB::transaction(function () use ($shop, $normalized, $isPrimary): ShopDomain {
                Shop::query()->whereKey($shop->getKey())->lockForUpdate()->firstOrFail();
                if ($isPrimary) {
                    $shop->domains()->update(['is_primary' => false]);
                }

                $domain = $shop->domains()->create([
                    'domain' => $normalized,
                    'type' => ShopDomainType::Subdomain,
                    'is_primary' => $isPrimary,
                    'status' => ShopDomainStatus::Active,
                    'activated_at' => now(),
                ]);
                $this->audit->record('domain.activated', 'domains', $domain, shop: $shop, newValues: [
                    'domain' => $domain->domain,
                    'status' => $domain->status->value,
                ]);

                return $domain;
            });
        } catch (QueryException $exception) {
            if (! ShopDomain::query()->where('domain', $normalized)->exists()) {
                throw $exception;
            }

            throw ValidationException::withMessages(['domain' => ['This domain is already registered.']]);
        }
    }

    public function approve(ShopDomain $domain, bool $isPrimary): ShopDomain
    {
        return DB::transaction(function () use ($domain, $isPrimary): ShopDomain {
            $lockedDomain = ShopDomain::query()->whereKey($domain->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedDomain->status !== ShopDomainStatus::Verified) {
                throw new ConflictHttpException('Only verified domains can be approved.');
            }

            $shop = Shop::query()->whereKey($lockedDomain->shop_id)->lockForUpdate()->firstOrFail();
            $previousStatus = $lockedDomain->status->value;
            $hasPrimary = $shop->domains()->where('is_primary', true)->exists();
            $makePrimary = $isPrimary || ! $hasPrimary;

            if ($makePrimary) {
                $shop->domains()->update(['is_primary' => false]);
            }

            $lockedDomain->update([
                'status' => ShopDomainStatus::Active,
                'is_primary' => $makePrimary,
                'activated_at' => now(),
            ]);
            $this->audit->record(
                'domain.activated',
                'domains',
                $lockedDomain,
                shop: $shop,
                oldValues: ['status' => $previousStatus],
                newValues: ['domain' => $lockedDomain->domain, 'status' => $lockedDomain->status->value],
            );

            return $lockedDomain->refresh();
        });
    }

    public function reject(ShopDomain $domain): ShopDomain
    {
        return DB::transaction(function () use ($domain): ShopDomain {
            $lockedDomain = ShopDomain::query()->whereKey($domain->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedDomain->status === ShopDomainStatus::Active) {
                throw new ConflictHttpException('An active domain cannot be rejected; suspend it instead.');
            }

            $oldStatus = $lockedDomain->status->value;
            $lockedDomain->update([
                'status' => ShopDomainStatus::Rejected,
                'is_primary' => false,
                'verification_token' => null,
            ]);
            $this->audit->record(
                'domain.rejected',
                'domains',
                $lockedDomain,
                shop: $lockedDomain->shop,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => ShopDomainStatus::Rejected->value],
            );

            return $lockedDomain->refresh();
        });
    }

    public function activate(ShopDomain $domain): ShopDomain
    {
        return DB::transaction(function () use ($domain): ShopDomain {
            $lockedDomain = ShopDomain::query()->whereKey($domain->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedDomain->status !== ShopDomainStatus::Suspended) {
                throw ValidationException::withMessages([
                    'domain' => ['Only suspended domains can be activated.'],
                ]);
            }

            $shop = Shop::query()->whereKey($lockedDomain->shop_id)->lockForUpdate()->firstOrFail();
            $hasPrimary = $shop->domains()->where('is_primary', true)->exists();
            $lockedDomain->update([
                'status' => ShopDomainStatus::Active,
                'is_primary' => ! $hasPrimary,
                'activated_at' => now(),
            ]);
            $this->audit->record(
                'domain.activated',
                'domains',
                $lockedDomain,
                shop: $shop,
                oldValues: ['status' => ShopDomainStatus::Suspended->value],
                newValues: ['status' => ShopDomainStatus::Active->value, 'is_primary' => $lockedDomain->is_primary],
            );

            return $lockedDomain->refresh();
        });
    }

    public function suspend(ShopDomain $domain): ShopDomain
    {
        return DB::transaction(function () use ($domain): ShopDomain {
            $lockedDomain = ShopDomain::query()->whereKey($domain->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedDomain->status !== ShopDomainStatus::Active) {
                throw new ConflictHttpException('Only active domains can be suspended.');
            }

            $lockedDomain->update(['status' => ShopDomainStatus::Suspended, 'is_primary' => false]);
            $this->audit->record(
                'domain.suspended',
                'domains',
                $lockedDomain,
                shop: $lockedDomain->shop,
                oldValues: ['status' => ShopDomainStatus::Active->value],
                newValues: ['status' => ShopDomainStatus::Suspended->value],
            );

            return $lockedDomain->refresh();
        });
    }

    private function ensureDomainIsAvailable(string $domain): void
    {
        if (ShopDomain::query()->where('domain', $domain)->exists()) {
            throw ValidationException::withMessages(['domain' => ['This domain is already registered.']]);
        }
    }
}
