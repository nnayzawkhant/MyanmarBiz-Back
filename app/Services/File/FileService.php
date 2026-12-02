<?php

namespace App\Services\File;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Models\Shop;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class FileService
{
    public function __construct(
        private readonly ImageService $imageService,
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function store(
        UploadedFile $upload,
        FileCategory $category,
        FileVisibility $visibility,
        ?Shop $shop,
        User $uploader,
    ): StoredFile {
        if (! $category->isUploadable()) {
            throw new RuntimeException('Generated document categories cannot be uploaded.');
        }

        if ($visibility === FileVisibility::Public && ! $category->isImage()) {
            throw new RuntimeException('Only approved image categories can be public.');
        }
        if ($shop) {
            $this->subscriptions->assertLimit($shop, 'storage_limit', (int) $upload->getSize());
        }

        $uuid = (string) Str::uuid();
        $extension = strtolower($upload->extension());
        $basePath = $shop
            ? "shops/{$shop->getKey()}/{$category->value}/{$uuid}"
            : "users/{$uploader->getKey()}/{$category->value}/{$uuid}";
        $disk = $visibility === FileVisibility::Public
            ? config('file-management.public_disk')
            : config('file-management.private_disk');
        $originalName = $this->safeOriginalName($upload->getClientOriginalName());
        $originalPath = "{$basePath}/original.{$extension}";
        $metadata = [];
        $primaryPath = $originalPath;

        try {
            if (! Storage::disk($disk)->putFileAs($basePath, $upload, "original.{$extension}")) {
                throw new RuntimeException('Unable to store the uploaded file.');
            }

            if ($category->isImage()) {
                $imageMetadata = $this->imageService->optimizeAndCreateThumbnail(
                    $upload,
                    $disk,
                    $basePath,
                    $extension,
                );
                $primaryPath = $imageMetadata['optimized_path'];
                $metadata = [
                    ...$imageMetadata,
                    'original_path' => $originalPath,
                ];
            }

            return DB::transaction(fn (): StoredFile => StoredFile::query()->create([
                'uuid' => $uuid,
                'shop_id' => $shop?->getKey(),
                'uploaded_by' => $uploader->getKey(),
                'disk' => $disk,
                'path' => $primaryPath,
                'original_name' => $originalName,
                'filename' => basename($primaryPath),
                'mime_type' => $upload->getMimeType() ?: 'application/octet-stream',
                'extension' => $extension,
                'size' => $upload->getSize(),
                'visibility' => $visibility,
                'category' => $category,
                'metadata' => $metadata ?: null,
            ]));
        } catch (Throwable $exception) {
            Storage::disk($disk)->deleteDirectory($basePath);

            throw $exception;
        }
    }

    public function storeGenerated(
        string $contents,
        string $filename,
        FileCategory $category,
        ?Shop $shop,
        ?User $uploader,
    ): StoredFile {
        if (! in_array($category, [FileCategory::Invoice, FileCategory::Receipt, FileCategory::Report], true)) {
            throw new RuntimeException('Generated file category must be an invoice, receipt, or report.');
        }
        if ($shop) {
            $this->subscriptions->assertLimit($shop, 'storage_limit', strlen($contents));
        }

        $uuid = (string) Str::uuid();
        $basePath = $shop
            ? "shops/{$shop->getKey()}/{$category->value}/{$uuid}"
            : "documents/{$category->value}/{$uuid}";
        $path = "{$basePath}/{$uuid}.pdf";
        $disk = config('file-management.private_disk');

        try {
            if (! Storage::disk($disk)->put($path, $contents)) {
                throw new RuntimeException('Unable to store the generated PDF.');
            }

            return DB::transaction(fn (): StoredFile => StoredFile::query()->create([
                'uuid' => $uuid,
                'shop_id' => $shop?->getKey(),
                'uploaded_by' => $uploader?->getKey(),
                'disk' => $disk,
                'path' => $path,
                'original_name' => $this->safeOriginalName($filename),
                'filename' => "{$uuid}.pdf",
                'mime_type' => 'application/pdf',
                'extension' => 'pdf',
                'size' => strlen($contents),
                'visibility' => FileVisibility::Private,
                'category' => $category,
                'metadata' => null,
            ]));
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($path);

            throw $exception;
        }
    }

    public function delete(StoredFile $file): void
    {
        $paths = [$file->path, ...array_filter([
            $file->metadata['original_path'] ?? null,
            $file->metadata['thumbnail_path'] ?? null,
            $file->metadata['optimized_path'] ?? null,
        ])];

        if (! Storage::disk($file->disk)->delete($paths)) {
            throw new RuntimeException('Unable to delete the stored file content.');
        }

        $file->delete();
    }

    public function publicUrl(StoredFile $file): string
    {
        if ($file->visibility !== FileVisibility::Public) {
            throw new RuntimeException('Private files do not have public URLs.');
        }

        return Storage::disk($file->disk)->url($file->path);
    }

    private function safeOriginalName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';

        return Str::limit(trim($name) ?: 'file', 255, '');
    }
}
