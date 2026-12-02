<?php

namespace App\Services\Review;

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Services\Customer\StorefrontCustomerService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ProductReviewService
{
    public function __construct(
        private readonly StorefrontCustomerService $storefrontCustomers,
    ) {}

    /** @return array{reviews: LengthAwarePaginator, rating_summary: array<string, mixed>} */
    public function paginateApproved(Shop $shop, Product $product, int $perPage): array
    {
        $query = ProductReview::query()
            ->forShop((int) $shop->getKey())
            ->where('product_id', $product->getKey())
            ->where('status', 'approved');

        $counts = (clone $query)
            ->selectRaw('rating, COUNT(*) as aggregate')
            ->groupBy('rating')
            ->pluck('aggregate', 'rating');
        $total = (int) $counts->sum();

        return [
            'reviews' => $query->with('shopCustomer')->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage),
            'rating_summary' => [
                'average_rating' => $total === 0
                    ? 0
                    : round((float) (clone $query)->avg('rating'), 2),
                'total_reviews' => $total,
                'distribution' => [
                    '5' => (int) ($counts[5] ?? 0),
                    '4' => (int) ($counts[4] ?? 0),
                    '3' => (int) ($counts[3] ?? 0),
                    '2' => (int) ($counts[2] ?? 0),
                    '1' => (int) ($counts[1] ?? 0),
                ],
            ],
        ];
    }

    /** @return array{eligible: bool, reason: ?string, review: ?ProductReview} */
    public function eligibility(User $user, Shop $shop, Product $product): array
    {
        $customer = $this->storefrontCustomers->resolve($user, $shop);
        $review = $this->findReview($shop, $customer, $product);

        if ($review) {
            return ['eligible' => false, 'reason' => 'already_reviewed', 'review' => $review];
        }

        $eligible = $this->hasEligiblePurchase($shop, $customer, $product);

        return [
            'eligible' => $eligible,
            'reason' => $eligible ? null : 'purchase_not_completed',
            'review' => null,
        ];
    }

    public function create(User $user, Shop $shop, Product $product, array $attributes): ProductReview
    {
        return DB::transaction(function () use ($user, $shop, $product, $attributes): ProductReview {
            $customer = $this->storefrontCustomers->resolve($user, $shop, lock: true);

            if ($this->findReview($shop, $customer, $product, lock: true)) {
                throw new ConflictHttpException('You have already reviewed this product.');
            }

            if (! $this->hasEligiblePurchase($shop, $customer, $product)) {
                throw ValidationException::withMessages([
                    'product' => ['A delivered or completed order containing this product is required to submit a review.'],
                ]);
            }

            return ProductReview::query()->create([
                'shop_id' => $shop->getKey(),
                'shop_customer_id' => $customer->getKey(),
                'product_id' => $product->getKey(),
                'rating' => $attributes['rating'],
                'content' => $attributes['content'],
                'status' => 'pending',
            ])->load('shopCustomer');
        }, 3);
    }

    private function findReview(
        Shop $shop,
        ShopCustomer $customer,
        Product $product,
        bool $lock = false,
    ): ?ProductReview {
        $query = ProductReview::query()
            ->forShop((int) $shop->getKey())
            ->where('shop_customer_id', $customer->getKey())
            ->where('product_id', $product->getKey());

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function hasEligiblePurchase(Shop $shop, ShopCustomer $customer, Product $product): bool
    {
        return OrderItem::query()
            ->where('shop_id', $shop->getKey())
            ->where('product_id', $product->getKey())
            ->whereHas('order', fn ($orders) => $orders
                ->where('shop_id', $shop->getKey())
                ->where('customer_id', $customer->customer_id)
                ->whereIn('status', ['delivered', 'completed']))
            ->exists();
    }
}
