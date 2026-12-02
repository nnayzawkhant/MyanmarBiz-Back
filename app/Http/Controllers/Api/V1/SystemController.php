<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class SystemController extends Controller
{
    public function health(): JsonResponse
    {
        return $this->respond('API is healthy.', [
            'status' => 'ok',
        ]);
    }

    public function version(): JsonResponse
    {
        return $this->respond('API version information.', [
            'application' => config('app.name'),
            'version' => config('app.version'),
            'api_version' => 'v1',
        ]);
    }
}
