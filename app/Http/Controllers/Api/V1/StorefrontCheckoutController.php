<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Checkout\CheckoutRequest;
use App\Http\Requests\Api\V1\Customer\CustomerAddressRequest;
use App\Http\Resources\Api\V1\Customer\CustomerAddressResource;
use App\Http\Resources\Api\V1\Checkout\OrderItemResource;
use App\Http\Resources\Api\V1\Checkout\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Models\Shop;
use App\Services\Checkout\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class StorefrontCheckoutController extends Controller
{
    public function __construct(private readonly CheckoutService $checkoutService) {}

    public function show(Request $request): JsonResponse
    {
        $shop = $this->currentShop($request);
        $checkout = $this->checkoutService->prepare($request->user(), $shop);

        return ApiResponse::success('Checkout information retrieved successfully.', [
            'addresses' => CustomerAddressResource::collection($checkout['addresses'])->resolve($request),
            'payment_options' => $checkout['payment_options'],
            'pricing' => $checkout['pricing'],
        ]);
    }

    public function store(CheckoutRequest $request): JsonResponse
    {
        $result = $this->checkoutService->checkout(
            $request->user(),
            $this->currentShop($request),
            $request->validated(),
        );
        $order = $result['order'];

        return ApiResponse::success('Checkout completed successfully.', [
            'order' => OrderResource::make($order)->resolve($request),
            'items' => OrderItemResource::collection($order->items)->resolve($request),
            'pricing' => $result['pricing'],
            'payment_options' => $result['payment_options'],
        ], status: 201);
    }

    public function storeAddress(CustomerAddressRequest $request): JsonResponse
    {
        $address = $this->checkoutService->createAddress(
            $request->user(),
            $this->currentShop($request),
            $request->validated(),
        );

        return ApiResponse::success('Customer address created successfully.', [
            'address' => CustomerAddressResource::make($address)->resolve($request),
        ], status: 201);
    }

    public function updateAddress(
        CustomerAddressRequest $request,
        int $address,
    ): JsonResponse {
        $address = $this->checkoutService->updateAddress(
            $request->user(),
            $this->currentShop($request),
            $address,
            $request->validated(),
        );

        return ApiResponse::success('Customer address updated successfully.', [
            'address' => CustomerAddressResource::make($address)->resolve($request),
        ]);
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
