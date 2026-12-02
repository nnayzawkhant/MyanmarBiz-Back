<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Shop\ResolvedShopResource;
use App\Http\Resources\Api\V1\Shop\ShopDomainResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DomainController extends Controller
{
    public function resolve(Request $request): JsonResponse
    {
        $resolution = $request->attributes->get('domain_resolution');
        $shop = $resolution['shop'];
        $domain = $resolution['domain'];

        return ApiResponse::success('Request host resolved successfully.', [
            'shop' => $shop ? ResolvedShopResource::make($shop)->resolve($request) : null,
            'domain' => $domain ? ShopDomainResource::make($domain)->resolve($request) : null,
            'tenant' => [
                'type' => $resolution['type'],
                'host' => $resolution['host'],
                'shop_id' => $shop?->getKey(),
                'domain_id' => $domain?->getKey(),
            ],
        ]);
    }
}
