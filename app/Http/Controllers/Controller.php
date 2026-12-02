<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

abstract class Controller
{
    protected function respond(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return ApiResponse::success($message, $data, status: $status);
    }

    protected function respondWithResource(string $message, JsonResource $resource, int $status = 200): JsonResponse
    {
        return ApiResponse::resource($message, $resource, $status);
    }

    protected function respondWithPagination(
        string $message,
        LengthAwarePaginator $paginator,
        callable $transform,
    ): JsonResponse {
        return ApiResponse::paginated($message, $paginator, $transform);
    }

    protected function paginate(Builder $query, int $perPage): LengthAwarePaginator
    {
        return $query->paginate($perPage)->withQueryString();
    }
}
