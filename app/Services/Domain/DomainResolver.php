<?php

namespace App\Services\Domain;

use App\Enums\ShopStatus;
use App\Models\Shop;
use App\Models\ShopDomain;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DomainResolver
{
    /**
     * @return array{type: string, host: string, shop: Shop|null, domain: ShopDomain|null}
     */
    public function resolve(Request $request): array
    {
        $host = $this->normalizeHost($request->getHost());
        $platformDomain = $this->normalizeConfiguredDomain((string) config('tenancy.platform_domain'));
        $adminHost = mb_strtolower((string) config('tenancy.admin_subdomain')).'.'.$platformDomain;

        if ($host === $platformDomain || $host === 'www.'.$platformDomain) {
            return ['type' => 'platform', 'host' => $host, 'shop' => null, 'domain' => null];
        }

        if ($host === $adminHost) {
            return ['type' => 'admin', 'host' => $host, 'shop' => null, 'domain' => null];
        }

        if ($this->isLocalHost($host)) {
            if (app()->environment(['local', 'testing'])) {
                $domain = ShopDomain::query()
                    ->where('domain', $host)
                    ->where('status', 'active')
                    ->with('shop')
                    ->first();

                if (
                    $domain?->shop
                    && ! in_array($domain->shop->status, [ShopStatus::Suspended, ShopStatus::Inactive], true)
                ) {
                    return [
                        'type' => 'shop',
                        'host' => $host,
                        'shop' => $domain->shop,
                        'domain' => $domain,
                    ];
                }
            }

            if (config('tenancy.allow_public_localhost_single_shop')) {
                $shops = Shop::query()
                    ->active()
                    ->orderBy('id')
                    ->limit(2)
                    ->get();

                if ($shops->count() > 1) {
                    throw new ConflictHttpException('Multiple active shops exist; use a configured shop domain.');
                }

                if ($shop = $shops->first()) {
                    return ['type' => 'shop', 'host' => $host, 'shop' => $shop, 'domain' => null];
                }
            }

            return ['type' => 'development', 'host' => $host, 'shop' => null, 'domain' => null];
        }

        $domain = ShopDomain::query()
            ->where('domain', $host)
            ->where('status', 'active')
            ->with('shop')
            ->first();

        if (! $domain || ! $domain->shop || in_array($domain->shop->status, [ShopStatus::Suspended, ShopStatus::Inactive], true)) {
            throw new NotFoundHttpException('No active shop is configured for this host.');
        }

        return [
            'type' => 'shop',
            'host' => $host,
            'shop' => $domain->shop,
            'domain' => $domain,
        ];
    }

    public function normalizeHost(string $host): string
    {
        $host = trim($host);
        $unwrappedHost = trim($host, '[]');
        if ($unwrappedHost === '::1') {
            return $unwrappedHost;
        }

        if (
            $host === ''
            || str_contains($host, '://')
            || str_contains($host, '/')
            || str_contains($host, '@')
            || str_contains($host, ':')
            || preg_match('/[\x00-\x20\x7f]/', $host)
        ) {
            throw ValidationException::withMessages(['domain' => ['The host is invalid.']]);
        }

        $host = rtrim(mb_strtolower($host), '.');
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) {
                throw ValidationException::withMessages(['domain' => ['The host is invalid.']]);
            }
            $host = mb_strtolower($ascii);
        }

        if (! $this->isLocalHost($host) && filter_var($host, FILTER_VALIDATE_IP)) {
            throw ValidationException::withMessages(['domain' => ['IP addresses are not valid shop domains.']]);
        }

        return $host;
    }

    public function normalizeSubmittedDomain(string $domain, string $type): string
    {
        $normalized = $this->normalizeHost($domain);

        if (
            $this->isLocalHost($normalized)
            || ! str_contains($normalized, '.')
            || ! filter_var($normalized, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        ) {
            throw ValidationException::withMessages(['domain' => ['Enter a valid public domain name.']]);
        }

        $platformDomain = $this->normalizeConfiguredDomain((string) config('tenancy.platform_domain'));
        if (
            $normalized === $platformDomain
            || ($type === 'custom' && str_ends_with($normalized, '.'.$platformDomain))
        ) {
            throw ValidationException::withMessages(['domain' => ['Platform-owned domains are reserved.']]);
        }

        if ($type === 'subdomain') {
            $suffix = '.'.$platformDomain;
            $label = str_ends_with($normalized, $suffix)
                ? substr($normalized, 0, -strlen($suffix))
                : '';

            if (
                $label === ''
                || str_contains($label, '.')
                || in_array($label, ['www', (string) config('tenancy.admin_subdomain'), 'api'], true)
            ) {
                throw ValidationException::withMessages([
                    'domain' => ['A shop subdomain must be a non-reserved name under the platform domain.'],
                ]);
            }
        } elseif ($type !== 'custom') {
            throw ValidationException::withMessages(['type' => ['The domain type is invalid.']]);
        }

        return $normalized;
    }

    private function normalizeConfiguredDomain(string $domain): string
    {
        return rtrim(mb_strtolower(trim($domain)), '.');
    }

    private function isLocalHost(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
    }
}
