<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Models\StoredFile;
use App\Services\File\PDFService;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

class GeneratePdfJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $fileId,
        public readonly string $type,
        public readonly array $data,
    ) {}

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(PDFService $pdfService, SubscriptionService $subscriptions): void
    {
        $file = StoredFile::query()->findOrFail($this->fileId);
        if (($file->metadata['status'] ?? null) === 'ready') {
            return;
        }

        $contents = $pdfService->render($this->type, $this->data);
        if ($file->shop_id) {
            $subscriptions->assertLimit(Shop::query()->findOrFail($file->shop_id), 'storage_limit', strlen($contents));
        }
        if (! Storage::disk($file->disk)->put($file->path, $contents)) {
            throw new \RuntimeException('Unable to store the generated PDF.');
        }

        $file->forceFill([
            'size' => strlen($contents),
            'metadata' => ['status' => 'ready'],
        ])->save();
    }

    public function failed(?Throwable $exception): void
    {
        $file = StoredFile::query()->find($this->fileId);
        if ($file) {
            $file->forceFill(['metadata' => ['status' => 'failed']])->save();
        }
    }
}
