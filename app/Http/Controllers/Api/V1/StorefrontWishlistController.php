<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Wishlist\AddWishlistItemRequest;
use App\Http\Resources\Api\V1\Wishlist\WishlistItemResource;
use App\Http\Responses\ApiResponse;
use App\Models\Shop;
use App\Models\WishlistItem;
use App\Services\Wishlist\WishlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class StorefrontWishlistController extends Controller
{
    public function __construct(private readonly WishlistService $wishlistService) {}

    public function index(Request $request): JsonResponse
    {
        $items = $this->wishlistService->items($request->user(), $this->currentShop($request));

        return ApiResponse::success('Wishlist retrieved successfully.', [
            'items' => $items->map(
                static fn (WishlistItem $item): array => WishlistItemResource::make($item)->resolve($request),
            )->values()->all(),
            'count' => $items->count(),
        ]);
    }

    public function store(AddWishlistItemRequest $request): JsonResponse
    {
        $result = $this->wishlistService->add(
            $request->user(),
            $this->currentShop($request),
            (int) $request->validated('product_id'),
        );

        return ApiResponse::success(
            $result['created'] ? 'Product added to wishlist.' : 'Product is already in the wishlist.',
            ['item' => WishlistItemResource::make($result['item'])->resolve($request)],
            status: $result['created'] ? 201 : 200,
        );
    }

    public function destroy(Request $request, int $item): JsonResponse
    {
        $this->wishlistService->remove($request->user(), $this->currentShop($request), $item);

        return ApiResponse::success('Product removed from wishlist.');
    }

    private function currentShop(Request $request): Shop
    {
        $resolution = $request->attributes->get('domain_resolution');
        $shop = is_array($resolution) ? ($resolution['shop'] ?? null) : null;

        if (! $shop instanceof Shop || $shop->status->value !== 'active') {
            throw new NotFoundHttpException('No active shop is configured for this host.');
        }

        return $shop;
    }
}
