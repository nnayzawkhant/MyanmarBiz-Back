<?php

namespace Tests\Feature\Api\V1;

use App\Http\Requests\Api\ApiListRequest;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Support\ApiQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ApiFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_request_validates_common_pagination_inputs(): void
    {
        Route::get('/api/v1/test-list-request', function (ApiListRequest $request) {
            return response()->json(['per_page' => $request->perPage()]);
        });

        $this->getJson('/api/v1/test-list-request?per_page=50')
            ->assertOk()
            ->assertJsonPath('per_page', 50);

        $this->getJson('/api/v1/test-list-request?per_page=101')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Validation failed.');
    }

    public function test_api_query_only_applies_allowlisted_search_filters_and_sorting(): void
    {
        User::factory()->create(['name' => 'Zed Shirt', 'email' => 'zed@example.com']);
        User::factory()->create(['name' => 'Aye Shirt', 'email' => 'aye@example.com']);
        User::factory()->create(['name' => 'Other Product', 'email' => 'other@example.com']);

        $request = request()->create('/?search=shirt&email=aye%40example.com&sort=-name');
        $users = app(ApiQuery::class)->apply(
            User::query(),
            $request,
            searchable: ['name', 'email'],
            filterable: ['email'],
            sortable: ['name'],
        )->get();

        $this->assertSame(['Aye Shirt'], $users->pluck('name')->all());
    }

    public function test_api_query_rejects_non_allowlisted_sort_fields(): void
    {
        $request = request()->create('/?sort=password');

        try {
            app(ApiQuery::class)->apply(User::query(), $request, sortable: ['name']);
            $this->fail('A disallowed sort field should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sort', $exception->errors());
        }
    }

    public function test_paginated_response_uses_standard_metadata(): void
    {
        $paginator = new LengthAwarePaginator(
            collect([['id' => 7]]),
            total: 3,
            perPage: 1,
            currentPage: 2,
        );

        $response = ApiResponse::paginated('Results.', $paginator, fn (array $item) => $item)->getData(true);

        $this->assertSame([['id' => 7]], $response['data']);
        $this->assertSame([
            'current_page' => 2,
            'per_page' => 1,
            'total' => 3,
            'last_page' => 3,
            'from' => 2,
            'to' => 2,
        ], $response['meta']);
    }
}
