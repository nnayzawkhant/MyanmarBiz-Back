<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_health_and_version_endpoints_use_the_success_envelope(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'API is healthy.',
                'data' => ['status' => 'ok'],
            ])
            ->assertJsonPath('meta', []);

        $this->getJson('/api/v1/version')
            ->assertOk()
            ->assertJsonPath('data.api_version', 'v1')
            ->assertJsonPath('data.application', 'MyanmarBiz');
    }

    public function test_api_exceptions_use_the_error_envelope_without_internal_details(): void
    {
        $this->getJson('/api/v1/not-found')
            ->assertNotFound()
            ->assertExactJson([
                'success' => false,
                'message' => 'Resource not found.',
                'errors' => [],
            ]);
    }

    public function test_api_validation_exceptions_include_field_errors(): void
    {
        Route::get('/api/v1/test-validation', function () {
            throw ValidationException::withMessages([
                'name' => ['The name field is required.'],
            ]);
        });

        $this->getJson('/api/v1/test-validation')
            ->assertUnprocessable()
            ->assertExactJson([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => ['name' => ['The name field is required.']],
            ]);
    }

    public function test_api_internal_errors_do_not_expose_exception_details(): void
    {
        Route::get('/api/v1/test-server-error', function () {
            throw new \RuntimeException('sensitive database detail');
        });

        $this->getJson('/api/v1/test-server-error')
            ->assertInternalServerError()
            ->assertExactJson([
                'success' => false,
                'message' => 'An unexpected error occurred.',
                'errors' => [],
            ])
            ->assertDontSee('sensitive database detail');
    }

    public function test_cors_preflight_allows_configured_origins_only(): void
    {
        $this->call('OPTIONS', '/api/v1/health', server: [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ])->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000');

        $this->call('OPTIONS', '/api/v1/health', server: [
            'HTTP_ORIGIN' => 'https://myanmar-biz-admin.vercel.app',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://myanmar-biz-admin.vercel.app');

        $this->call('OPTIONS', '/api/v1/health', server: [
            'HTTP_ORIGIN' => 'https://untrusted.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ])->assertNoContent()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_myanmar_timezone_and_cors_origins_are_configured(): void
    {
        $this->assertSame('Asia/Yangon', config('app.timezone'));
        $this->assertContains('http://localhost:3000', config('cors.allowed_origins'));
        $this->assertFalse(config('cors.supports_credentials'));
    }

    public function test_authentication_routes_are_exposed_but_business_routes_are_not(): void
    {
        $this->postJson('/api/v1/auth/login')->assertUnprocessable();
        $this->getJson('/api/v1/products')->assertNotFound();
    }
}
