<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\File\UploadFileRequest;
use App\Http\Resources\Api\V1\File\StoredFileResource;
use App\Http\Responses\ApiResponse;
use App\Models\StoredFile;
use App\Services\File\FileService;
use App\Services\Tenant\TenantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileController extends Controller
{
    public function __construct(
        private readonly FileService $fileService,
        private readonly TenantResolver $tenantResolver,
    ) {}

    public function store(UploadFileRequest $request): JsonResponse
    {
        $category = FileCategory::from($request->validated('category'));
        $visibility = FileVisibility::from($request->validated('visibility', 'private'));
        $shop = $this->tenantResolver->resolve($request);
        Gate::authorize('create', [StoredFile::class, $shop, $category->value]);

        $file = $this->fileService->store(
            $request->file('file'),
            $category,
            $visibility,
            $shop,
            $request->user(),
        );

        return ApiResponse::success(
            'File uploaded successfully.',
            ['file' => StoredFileResource::make($file)->resolve($request)],
            status: 201,
        );
    }

    public function show(Request $request, StoredFile $file): StreamedResponse|RedirectResponse
    {
        if ($file->visibility === FileVisibility::Public) {
            return redirect()->away($this->fileService->publicUrl($file));
        }

        abort_unless($request->user(), 401);
        Gate::authorize('view', $file);

        return $this->stream($file, $file->path, true);
    }

    public function thumbnail(Request $request, StoredFile $file): StreamedResponse|RedirectResponse
    {
        $thumbnailPath = $file->metadata['thumbnail_path'] ?? null;
        abort_unless(is_string($thumbnailPath), 404, 'No thumbnail is available.');

        if ($file->visibility === FileVisibility::Public) {
            return redirect()->away(Storage::disk($file->disk)->url($thumbnailPath));
        }

        abort_unless($request->user(), 401);
        Gate::authorize('view', $file);

        return $this->stream($file, $thumbnailPath, false);
    }

    public function destroy(Request $request, StoredFile $file): JsonResponse
    {
        abort_unless($request->user(), 401);
        Gate::authorize('delete', $file);
        $this->fileService->delete($file);

        return ApiResponse::success('File deleted successfully.');
    }

    private function stream(StoredFile $file, string $path, bool $download): StreamedResponse
    {
        $disk = Storage::disk($file->disk);
        abort_unless($disk->exists($path), 404, 'File content was not found.');

        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to open the stored file for reading.');
        }

        $filename = $download ? $file->filename : 'thumbnail.'.$file->extension;
        $disposition = $download ? 'attachment' : 'inline';

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $file->mime_type,
            'Content-Disposition' => "{$disposition}; filename=\"".addcslashes($filename, '"\\').'"',
            'Content-Length' => (string) $disk->size($path),
            'Cache-Control' => $file->visibility === FileVisibility::Private ? 'private, no-store' : 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
        ]);
    }
}
