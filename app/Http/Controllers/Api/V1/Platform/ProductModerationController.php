<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Product;
use App\Services\Audit\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductModerationController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeModeration($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['active', 'draft', 'archived'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $products = Product::query()
            ->with(['shop:id,name', 'category:id,name'])
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($products) use ($search): void {
                    $products->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%")
                        ->orWhereHas('shop', fn ($shops) => $shops->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->orderByDesc('created_at')
            ->paginate(min(max((int) $request->query('per_page', 20), 1), 100));

        return ApiResponse::paginated('Products retrieved for platform moderation.', $products, fn (Product $product): array => [
            'id' => $product->getKey(),
            'name' => $product->name,
            'sku' => $product->sku,
            'shop_id' => $product->shop_id,
            'shop_name' => $product->shop?->name ?? 'Unknown shop',
            'currency' => $product->shop?->currency,
            'category_name' => $product->category?->name,
            'selling_price' => (string) $product->selling_price,
            'status' => $product->status,
            'created_at' => $product->created_at?->toISOString(),
        ]);
    }

    public function destroy(Request $request, Product $product): JsonResponse
    {
        $this->authorizeModeration($request);
        $attributes = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000', 'not_regex:/^\s*$/'],
        ]);
        $oldValues = [
            'name' => $product->name,
            'sku' => $product->sku,
            'status' => $product->status,
        ];

        DB::transaction(function () use ($product, $request, $oldValues, $attributes): void {
            $product->delete();
            $this->audit->record(
                'product.moderated_removed',
                'products',
                $product,
                $request->user(),
                oldValues: $oldValues,
                newValues: ['reason' => $attributes['reason']],
            );
        });

        return ApiResponse::success('Product removed from the shop catalog.', [
            'product' => [
                'id' => $product->getKey(),
                'deleted_at' => $product->deleted_at?->toISOString(),
            ],
        ]);
    }

    private function authorizeModeration(Request $request): void
    {
        abort_unless($request->user()?->hasPermission('platform.products.moderate'), 403);
    }
}
