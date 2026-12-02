<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Symfony\Component\HttpKernel\Exception\HttpException;

class NotificationController extends Controller
{
    public function customerIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'filter' => ['sometimes', 'string', 'in:all,unread'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $notifications = $this->customerNotifications($request);
        if (($validated['filter'] ?? 'all') === 'unread') {
            $notifications->whereNull('read_at');
        }

        $page = $notifications->latest('created_at')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return ApiResponse::paginated(
            'Customer notifications retrieved successfully.',
            $page,
            static fn (DatabaseNotification $notification): array => [
                'id' => $notification->getKey(),
                'type' => $notification->data['event'] ?? $notification->type,
                'title' => $notification->data['title'] ?? null,
                'message' => $notification->data['message'] ?? null,
                'context' => [
                    'order_id' => $notification->data['context']['order_id'] ?? null,
                ],
                'read_at' => $notification->read_at?->toISOString(),
                'created_at' => $notification->created_at?->toISOString(),
            ],
        );
    }

    public function customerUnreadCount(Request $request): JsonResponse
    {
        return ApiResponse::success('Unread customer notifications retrieved successfully.', [
            'count' => $this->customerNotifications($request)->whereNull('read_at')->count(),
        ]);
    }

    public function customerMarkRead(Request $request, string $notification): JsonResponse
    {
        $ownedNotification = $this->customerNotifications($request)
            ->whereKey($notification)
            ->firstOrFail();
        $ownedNotification->markAsRead();

        return ApiResponse::success('Notification marked as read.', [
            'id' => $ownedNotification->getKey(),
            'read_at' => $ownedNotification->read_at?->toISOString(),
        ]);
    }

    public function customerMarkAllRead(Request $request): JsonResponse
    {
        $updated = $this->customerNotifications($request)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return ApiResponse::success('Unread customer notifications marked as read.', [
            'updated' => $updated,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);
        $notifications = $request->user()->notifications()->latest('created_at')->paginate($perPage);

        return ApiResponse::paginated(
            'Notifications retrieved successfully.',
            $notifications,
            static fn (DatabaseNotification $notification): array => [
                'id' => $notification->getKey(),
                'type' => $notification->data['event'] ?? $notification->type,
                'title' => $notification->data['title'] ?? null,
                'message' => $notification->data['message'] ?? null,
                'shop_id' => $notification->data['shop_id'] ?? null,
                'url' => $notification->data['url'] ?? null,
                'context' => $notification->data['context'] ?? [],
                'read_at' => $notification->read_at?->toISOString(),
                'created_at' => $notification->created_at?->toISOString(),
            ],
        );
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        $ownedNotification = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $ownedNotification->markAsRead();

        return ApiResponse::success('Notification marked as read.', [
            'id' => $ownedNotification->getKey(),
            'read_at' => $ownedNotification->read_at?->toISOString(),
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $updated = $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return ApiResponse::success('Unread notifications marked as read.', [
            'updated' => $updated,
        ]);
    }

    private function customerNotifications(Request $request): MorphMany
    {
        abort_unless($request->user()->customerProfile()->exists(), 403);

        $resolution = $request->attributes->get('domain_resolution');
        $shop = is_array($resolution) ? ($resolution['shop'] ?? null) : null;
        if (! $shop instanceof Shop) {
            throw new HttpException(404, 'Shop context was not found.');
        }

        return $request->user()
            ->notifications()
            ->where('data->shop_id', $shop->getKey())
            ->whereIn('data->event', [
                'new_order',
                'order_status_changed',
                'payment_verified',
                'payment_rejected',
            ])
            ->where(function ($query): void {
                $query->where('data->url', 'like', '/api/v1/orders/%')
                    ->orWhere('data->url', 'like', '/api/v1/payments/%');
            });
    }
}
