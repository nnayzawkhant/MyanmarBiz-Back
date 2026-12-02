<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

class ApiResponse
{
    public static function success(
        string $message,
        mixed $data = null,
        mixed $meta = null,
        int $status = 200,
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta ?? (object) [],
        ], $status);
    }

    public static function resource(
        string $message,
        JsonResource $resource,
        int $status = 200,
    ): JsonResponse {
        return self::success($message, $resource->resolve(request()), status: $status);
    }

    public static function paginated(
        string $message,
        LengthAwarePaginator $paginator,
        callable $transform,
    ): JsonResponse {
        $data = $paginator->getCollection()->map($transform)->values();

        return self::success($message, $data, [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ]);
    }

    public static function error(
        string $message,
        array $errors = [],
        int $status = 400,
    ): JsonResponse {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], $status);
    }
}
