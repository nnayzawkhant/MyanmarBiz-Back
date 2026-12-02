<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Review\ProductReviewListRequest;
use App\Http\Requests\Api\V1\Review\StoreProductReviewRequest;
use App\Http\Resources\Api\V1\Review\ProductReviewResource;
use App\Http\Responses\ApiResponse;
use App\Models\Shop;
use App\Services\Product\ProductService;
use App\Services\Review\ProductReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class StorefrontProductReviewController extends Controller
{
    public function __construct(
        private readonly ProductService $products,
        private readonly ProductReviewService $reviews,
    ) {}

    public function index(string $slug, ProductReviewListRequest $request): JsonResponse
    {
        $shop = $this->currentShop($request);
        $product = $this->products->findStorefrontProduct($shop, $slug);
        $result = $this->reviews->paginateApproved(
            $shop,
            $product,
            (int) $request->validated('per_page', 10),
        );
        $paginator = $result['reviews'];

        return ApiResponse::success(
            'Product reviews retrieved successfully.',
            $paginator->getCollection()->map(
                static fn ($review): array => ProductReviewResource::make($review)->resolve($request),
            )->values()->all(),
            [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'rating_summary' => $result['rating_summary'],
            ],
        );
    }

    public function eligibility(string $slug, Request $request): JsonResponse
    {
        $shop = $this->currentShop($request);
        $product = $this->products->findStorefrontProduct($shop, $slug);
        $result = $this->reviews->eligibility($request->user(), $shop, $product);

        return ApiResponse::success('Product review eligibility retrieved successfully.', [
            'eligible' => $result['eligible'],
            'reason' => $result['reason'],
            'review' => $result['review']
                ? ProductReviewResource::make($result['review'])->resolve($request)
                : null,
        ]);
    }

    public function store(string $slug, StoreProductReviewRequest $request): JsonResponse
    {
        $shop = $this->currentShop($request);
        $product = $this->products->findStorefrontProduct($shop, $slug);
        $review = $this->reviews->create(
            $request->user(),
            $shop,
            $product,
            $request->validated(),
        );

        return ApiResponse::success(
            'Your review was submitted and is waiting for approval.',
            ['review' => ProductReviewResource::make($review)->resolve($request)],
            status: 201,
        );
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
