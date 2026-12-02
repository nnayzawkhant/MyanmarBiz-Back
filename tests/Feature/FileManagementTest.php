<?php

namespace Tests\Feature;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Jobs\GeneratePdfJob;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\StoredFile;
use App\Models\User;
use App\Models\UserRole;
use App\Services\File\ImageService;
use App\Services\File\PDFService;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FileManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_customer_can_upload_a_private_document_without_exposing_storage_paths(): void
    {
        $user = $this->customer();
        $token = $user->createToken('test')->plainTextToken;
        $upload = UploadedFile::fake()->create('identity.pdf', 10, 'application/pdf');

        $response = $this->withToken($token)->postJson('/api/v1/files', [
            'file' => $upload,
            'category' => 'customer_document',
        ])->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.file.visibility', 'private')
            ->assertJsonPath('data.file.category', 'customer_document');

        $this->assertDatabaseHas('files', [
            'id' => $response->json('data.file.id'),
            'shop_id' => null,
            'uploaded_by' => $user->id,
            'visibility' => 'private',
        ]);
        $this->assertArrayNotHasKey('path', $response->json('data.file'));
        $this->assertArrayNotHasKey('metadata', $response->json('data.file'));

        $file = StoredFile::findOrFail($response->json('data.file.id'));
        Storage::disk($file->disk)->assertExists($file->path);
    }

    public function test_customer_upload_uses_the_resolved_domain_instead_of_client_shop_id(): void
    {
        $shop = Shop::factory()->active()->create();
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'files-shop-example.com',
        ]);
        $user = $this->customer();
        $token = $user->createToken('test', ['api'])->plainTextToken;
        $otherShop = Shop::factory()->active()->create();

        $response = $this->withToken($token)->postJson("http://{$domain->domain}/api/v1/files", [
            'file' => UploadedFile::fake()->create('identity.pdf', 10, 'application/pdf'),
            'category' => 'customer_document',
            'shop_id' => $otherShop->id,
        ])->assertCreated();

        $file = StoredFile::findOrFail($response->json('data.file.id'));
        $this->assertSame($shop->id, $file->shop_id);

        $this->withToken($token)->get("http://{$domain->domain}/api/v1/files/{$file->id}")
            ->assertOk()
            ->assertStreamedContent(Storage::disk($file->disk)->get($file->path));
    }

    public function test_private_files_require_authentication(): void
    {
        $shop = Shop::factory()->active()->create();
        $file = $this->createFile($shop, FileCategory::ProductImage);

        $this->getJson("/api/v1/files/{$file->id}")->assertUnauthorized();
    }

    public function test_file_owner_can_stream_private_content_with_non_cacheable_headers(): void
    {
        $user = $this->customer();
        $file = $this->createFile(null, FileCategory::CustomerDocument, FileVisibility::Private, 'local', $user);
        Sanctum::actingAs($user);

        $this->get("/api/v1/files/{$file->id}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertStreamedContent('%PDF-1.4 test');
    }

    public function test_private_files_cannot_be_read_across_shops(): void
    {
        $shop = Shop::factory()->active()->create();
        $file = $this->createFile($shop, FileCategory::ProductImage);

        $otherShop = Shop::factory()->active()->create();
        $user = User::factory()->create();
        $role = Role::where('slug', 'shop-owner')->firstOrFail();
        $otherShop->members()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'shop_id' => $otherShop->id,
        ]);
        Sanctum::actingAs($user);

        $this->getJson("/api/v1/files/{$file->id}")->assertForbidden();
    }

    public function test_public_images_redirect_to_the_public_storage_url(): void
    {
        $shop = Shop::factory()->active()->create();
        $file = $this->createFile(
            $shop,
            FileCategory::ProductImage,
            FileVisibility::Public,
            'public',
        );

        $this->getJson("/api/v1/files/{$file->id}")
            ->assertRedirect(Storage::disk('public')->url($file->path));
    }

    public function test_owner_can_delete_an_uploaded_private_file_and_its_content(): void
    {
        $user = $this->customer();
        $token = $user->createToken('test')->plainTextToken;
        $file = $this->createFile(null, FileCategory::CustomerDocument, FileVisibility::Private, 'local', $user);

        $this->withToken($token)->deleteJson("/api/v1/files/{$file->id}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSoftDeleted('files', ['id' => $file->id]);
        Storage::disk('local')->assertMissing($file->path);
    }

    public function test_upload_validation_rejects_non_images_for_image_categories(): void
    {
        $user = $this->customer();
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/files', [
            'file' => UploadedFile::fake()->create('not-an-image.pdf', 10, 'application/pdf'),
            'category' => 'product_image',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
    }

    public function test_upload_validation_enforces_the_configured_image_size_limit(): void
    {
        $user = $this->customer();
        $token = $user->createToken('test')->plainTextToken;
        config(['file-management.max_image_kilobytes' => 0]);
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
            true,
        );

        $this->withToken($token)->postJson('/api/v1/files', [
            'file' => UploadedFile::fake()->createWithContent('image.png', $png),
            'category' => 'product_image',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
    }

    public function test_image_service_uses_original_image_when_gd_is_unavailable(): void
    {
        if (extension_loaded('gd')) {
            $this->markTestSkipped('This fallback only applies when the GD extension is unavailable.');
        }

        Log::shouldReceive('warning')
            ->once()
            ->with('GD is unavailable; retaining the original image without optimization or thumbnail.');

        $image = UploadedFile::fake()->create('product.png', 1, 'image/png');
        $result = app(ImageService::class)->optimizeAndCreateThumbnail(
            $image,
            'public',
            'shops/1/product_image/example',
            'png',
        );

        $this->assertSame('shops/1/product_image/example/original.png', $result['optimized_path']);
        $this->assertNull($result['thumbnail_path']);
    }

    public function test_shop_owner_can_upload_product_image_without_gd(): void
    {
        if (extension_loaded('gd')) {
            $this->markTestSkipped('This fallback only applies when the GD extension is unavailable.');
        }

        $owner = User::factory()->create();
        $shop = Shop::factory()->active()->create(['owner_id' => $owner->id]);
        $shop->members()->create([
            'user_id' => $owner->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::create([
            'user_id' => $owner->id,
            'role_id' => Role::where('slug', 'shop-owner')->firstOrFail()->id,
            'shop_id' => $shop->id,
        ]);
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'image-upload-example.com',
        ]);
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
            true,
        );

        $response = $this->withToken($owner->createToken('test')->plainTextToken)
            ->postJson("http://{$domain->domain}/api/v1/files", [
                'file' => UploadedFile::fake()->createWithContent('product.png', $png),
                'category' => 'product_image',
                'visibility' => 'public',
            ])->assertCreated()
            ->assertJsonPath('data.file.visibility', 'public')
            ->assertJsonPath('data.file.thumbnail_url', null);

        $file = StoredFile::findOrFail($response->json('data.file.id'));
        $this->assertSame($shop->id, $file->shop_id);
        $this->assertStringEndsWith('/original.png', $file->path);
        Storage::disk('public')->assertExists($file->path);
    }

    public function test_pdf_service_stores_private_documents_and_queues_large_jobs(): void
    {
        $service = app(PDFService::class);
        $file = $service->generate('invoice', [
            'number' => 'INV-100',
            'customer_name' => '<script>alert(1)</script>',
            'items' => [['description' => 'Item', 'quantity' => '1', 'unit_price' => '10.00', 'amount' => '10.00']],
            'total' => '10.00',
        ], null, null);

        $this->assertSame(FileCategory::Invoice, $file->category);
        $this->assertSame(FileVisibility::Private, $file->visibility);
        $this->assertStringStartsWith('%PDF-', Storage::disk($file->disk)->get($file->path));

        Queue::fake();
        $queued = $service->queue('report', ['title' => 'Monthly report'], null, null);

        $this->assertSame('queued', $queued->metadata['status']);
        Queue::assertPushed(GeneratePdfJob::class);

        (new GeneratePdfJob($queued->id, 'report', ['title' => 'Monthly report']))
            ->handle($service, app(SubscriptionService::class));

        $queued->refresh();
        $this->assertSame('ready', $queued->metadata['status']);
        $this->assertStringStartsWith('%PDF-', Storage::disk($queued->disk)->get($queued->path));
    }

    private function customer(): User
    {
        $user = User::factory()->create();
        $role = Role::where('slug', 'customer')->firstOrFail();
        UserRole::create(['user_id' => $user->id, 'role_id' => $role->id]);

        return $user;
    }

    private function createFile(
        ?Shop $shop,
        FileCategory $category,
        FileVisibility $visibility = FileVisibility::Private,
        string $disk = 'local',
        ?User $uploader = null,
    ): StoredFile {
        $path = "tests/{$category->value}-".uniqid().'.pdf';
        Storage::disk($disk)->put($path, '%PDF-1.4 test');

        return StoredFile::query()->create([
            'uuid' => (string) str()->uuid(),
            'shop_id' => $shop?->id,
            'uploaded_by' => $uploader?->id,
            'disk' => $disk,
            'path' => $path,
            'original_name' => 'test.pdf',
            'filename' => basename($path),
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size' => 13,
            'visibility' => $visibility,
            'category' => $category,
        ]);
    }
}
