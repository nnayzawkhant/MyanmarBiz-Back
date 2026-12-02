<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Cart\AddCartItemRequest;
use App\Http\Requests\Api\V1\Cart\UpdateCartItemRequest;
use App\Http\Resources\Api\V1\Cart\CartResource;
use App\Http\Responses\ApiResponse;
use App\Services\Cart\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StorefrontCartController extends Controller
{
    public function __construct(private readonly CartService $cartService) {}

    public function show(Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart($request->user());

        return ApiResponse::success('Cart retrieved successfully.', [
            'cart' => CartResource::make($cart)->resolve($request),
        ]);
    }

    public function store(AddCartItemRequest $request): JsonResponse
    {
        $cart = $this->cartService->addItem($request->user(), $request->validated());

        return ApiResponse::success('Cart item added successfully.', [
            'cart' => CartResource::make($cart)->resolve($request),
        ], status: 201);
    }

    public function update(UpdateCartItemRequest $request, int $item): JsonResponse
    {
        $cart = $this->cartService->updateItem(
            $request->user(),
            $item,
            $request->validated('quantity'),
        );

        return ApiResponse::success('Cart item updated successfully.', [
            'cart' => CartResource::make($cart)->resolve($request),
        ]);
    }

    public function destroyItem(Request $request, int $item): JsonResponse
    {
        $cart = $this->cartService->removeItem($request->user(), $item);

        return ApiResponse::success('Cart item removed successfully.', [
            'cart' => CartResource::make($cart)->resolve($request),
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $cart = $this->cartService->clear($request->user());

        return ApiResponse::success('Cart cleared successfully.', [
            'cart' => CartResource::make($cart)->resolve($request),
        ]);
    }
}
