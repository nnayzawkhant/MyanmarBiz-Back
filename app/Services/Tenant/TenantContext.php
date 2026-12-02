<?php

namespace App\Services\Tenant;

use App\Models\Shop;
use LogicException;

class TenantContext
{
    private ?Shop $shop = null;

    public function setCurrentShop(Shop $shop): void
    {
        if ($this->shop && $this->shop->isNot($shop)) {
            throw new LogicException('A different tenant is already set for this request.');
        }

        $this->shop = $shop;
    }

    public function currentShop(): Shop
    {
        return $this->shop ?? throw new LogicException('No tenant is set for this request.');
    }

    public function currentShopId(): int
    {
        return (int) $this->currentShop()->getKey();
    }
}
