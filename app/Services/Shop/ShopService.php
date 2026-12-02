<?php

namespace App\Services\Shop;

use App\Enums\SettingType;
use App\Enums\ShopMemberStatus;
use App\Enums\ShopStatus;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\ShopSetting;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Audit\AuditService;
use App\Services\Tenant\TenantContext;
use App\Services\Tenant\TenantQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

class ShopService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly TenantQuery $tenantQuery,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginatePlatformShops(array $filters): LengthAwarePaginator
    {
        $query = Shop::query();

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn ($query) => $query
                ->where('name', 'like', $search)
                ->orWhere('slug', 'like', $search)
                ->orWhere('code', 'like', $search)
                ->orWhere('email', 'like', $search));
        }

        $sort = $filters['sort'] ?? '-created_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');

        return $query
            ->orderBy($column, $direction)
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createPlatformShop(array $attributes): Shop
    {
        return DB::transaction(function () use ($attributes): Shop {
            $owner = User::query()->findOrFail($attributes['owner_id']);
            if ($owner->hasRole('platform-owner')) {
                throw ValidationException::withMessages([
                    'owner_id' => ['A Platform Owner cannot be assigned as a shop owner.'],
                ]);
            }
            $shop = Shop::query()->create([
                ...$this->profileAttributes($attributes),
                'slug' => $this->uniqueSlug($attributes['name']),
                'code' => $this->uniqueCode(),
                'owner_id' => $owner->getKey(),
                'status' => ShopStatus::Pending,
                'country' => $attributes['country'] ?? 'Myanmar',
                'timezone' => $attributes['timezone'] ?? 'Asia/Yangon',
                'currency' => strtoupper($attributes['currency'] ?? 'MMK'),
            ]);

            ShopMember::query()->updateOrCreate(
                ['shop_id' => $shop->getKey(), 'user_id' => $owner->getKey()],
                ['status' => ShopMemberStatus::Active, 'joined_at' => now()],
            );

            $ownerRole = Role::query()->where('slug', 'shop-owner')->firstOrFail();
            $ownerAssignment = UserRole::query()->firstOrCreate([
                'user_id' => $owner->getKey(),
                'role_id' => $ownerRole->getKey(),
                'shop_id' => $shop->getKey(),
            ]);
            $this->audit->record('shop.created', 'shops', $shop, shop: $shop, newValues: [
                'name' => $shop->name,
                'slug' => $shop->slug,
                'owner_id' => $shop->owner_id,
                'status' => $shop->status->value,
            ]);
            $this->audit->record('permission.changed', 'permissions', $ownerAssignment, shop: $shop, newValues: [
                'user_id' => $owner->getKey(),
                'role' => 'shop-owner',
            ]);

            return $shop;
        });
    }

    public function updatePlatformShop(Shop $shop, array $attributes): Shop
    {
        DB::transaction(function () use ($shop, $attributes): void {
            $shop = Shop::query()->lockForUpdate()->findOrFail($shop->getKey());
            $before = $this->shopSnapshot($shop);
            $shop->fill($this->profileAttributes($attributes));
            if (isset($attributes['status'])) {
                $shop->status = ShopStatus::from($attributes['status']);
            }
            $shop->save();
            $this->audit->record(
                'shop.updated',
                'shops',
                $shop,
                shop: $shop,
                oldValues: $before,
                newValues: $this->shopSnapshot($shop),
            );
        });

        return $shop->refresh();
    }

    public function updateCurrentShop(array $attributes): Shop
    {
        $shop = DB::transaction(function () use ($attributes): Shop {
            $shop = Shop::query()->lockForUpdate()->findOrFail($this->tenantContext->currentShopId());
            $before = $this->shopSnapshot($shop);
            $shop->fill($this->profileAttributes($attributes));
            $shop->save();
            $this->audit->record(
                'shop.updated',
                'shops',
                $shop,
                shop: $shop,
                oldValues: $before,
                newValues: $this->shopSnapshot($shop),
            );

            return $shop;
        });

        return $shop->refresh();
    }

    public function setPlatformShopStatus(Shop $shop, ShopStatus $status): Shop
    {
        return DB::transaction(function () use ($shop, $status): Shop {
            $locked = Shop::query()->lockForUpdate()->findOrFail($shop->getKey());
            $oldStatus = $locked->status->value;
            $locked->status = $status;
            $locked->save();
            $this->audit->record(
                'shop.status_updated',
                'shops',
                $locked,
                shop: $locked,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => $status->value],
            );

            return $locked->refresh();
        });
    }

    public function deletePlatformShop(Shop $shop): void
    {
        $shop->delete();
    }

    /**
     * @return list<array{key: string, type: string, value: mixed}>
     *
     * @throws JsonException
     */
    public function currentSettings(): array
    {
        $query = $this->tenantQuery->forCurrentTenant(ShopSetting::query());

        return $query->orderBy('key')->get()->map(static fn (ShopSetting $setting): array => [
            'key' => $setting->key,
            'type' => $setting->type->value,
            'value' => $setting->typedValue(),
        ])->all();
    }

    /**
     * @param  list<array{key: string, type: string, value: mixed}>  $settings
     * @return list<array{key: string, type: string, value: mixed}>
     *
     * @throws JsonException
     */
    public function updateCurrentSettings(array $settings): array
    {
        return DB::transaction(function () use ($settings): array {
            $shop = $this->tenantContext->currentShop();

            foreach ($settings as $setting) {
                $type = SettingType::from($setting['type']);
                ShopSetting::query()->updateOrCreate(
                    ['shop_id' => $shop->getKey(), 'key' => $setting['key']],
                    [
                        'type' => $type,
                        'value' => $this->serializeSettingValue($setting['value'], $type),
                    ],
                );
            }

            return $this->currentSettings();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function profileAttributes(array $attributes): array
    {
        $allowed = [
            'name', 'logo_file_id', 'description', 'phone', 'email', 'address', 'city', 'township',
            'state', 'country', 'timezone', 'currency',
        ];
        $profile = array_intersect_key($attributes, array_flip($allowed));

        if (array_key_exists('currency', $profile)) {
            $profile['currency'] = strtoupper($profile['currency']);
        }

        return $profile;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 160, '');
        $base = $base !== '' ? $base : 'shop';

        do {
            $slug = $base.'-'.Str::lower(Str::random(8));
        } while (Shop::withTrashed()->where('slug', $slug)->exists());

        return $slug;
    }

    private function uniqueCode(): string
    {
        do {
            $code = 'MB-'.Str::upper(Str::random(8));
        } while (Shop::withTrashed()->where('code', $code)->exists());

        return $code;
    }

    /** @return array<string, mixed> */
    private function shopSnapshot(Shop $shop): array
    {
        return [
            'name' => $shop->name,
            'logo_file_id' => $shop->logo_file_id,
            'description' => $shop->description,
            'phone' => $shop->phone,
            'email' => $shop->email,
            'address' => $shop->address,
            'city' => $shop->city,
            'township' => $shop->township,
            'state' => $shop->state,
            'country' => $shop->country,
            'timezone' => $shop->timezone,
            'currency' => $shop->currency,
            'status' => $shop->status?->value ?? $shop->status,
        ];
    }

    /**
     * @throws JsonException
     */
    private function serializeSettingValue(mixed $value, SettingType $type): ?string
    {
        return match ($type) {
            SettingType::String => $value,
            SettingType::Integer, SettingType::Decimal => (string) $value,
            SettingType::Boolean => $value === true || $value === 1 || $value === '1' || $value === 'true'
                ? 'true'
                : 'false',
            SettingType::Json => json_encode($value, JSON_THROW_ON_ERROR),
        };
    }
}
