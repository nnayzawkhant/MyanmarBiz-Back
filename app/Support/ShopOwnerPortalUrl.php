<?php

namespace App\Support;

use App\Models\Shop;

class ShopOwnerPortalUrl
{
    /**
     * @param  array<string, string>  $query
     */
    public static function to(Shop $shop, string $path, array $query): string
    {
        $domain = $shop->domains()
            ->where('status', 'active')
            ->where('is_primary', true)
            ->value('domain');
        $origin = $domain
            ? (app()->environment('local', 'testing') ? 'http://' : 'https://').$domain
            : rtrim((string) config('services.frontend_url', 'http://localhost:5173'), '/');

        return $origin.$path.'?'.http_build_query($query);
    }
}
