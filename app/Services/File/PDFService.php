<?php

namespace App\Services\File;

use App\Enums\FileCategory;
use App\Jobs\GeneratePdfJob;
use App\Models\Shop;
use App\Models\StoredFile;
use App\Models\User;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class PDFService
{
    public function __construct(private readonly FileService $fileService) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function generate(string $type, array $data, ?Shop $shop, ?User $uploader): StoredFile
    {
        $category = $this->category($type);

        return $this->fileService->storeGenerated(
            $this->render($type, $data),
            $this->filename($type, $data),
            $category,
            $shop,
            $uploader,
        );
    }

    /**
     * Queue a document and return its private file record while it is being generated.
     *
     * @param  array<string, mixed>  $data
     */
    public function queue(string $type, array $data, ?Shop $shop, ?User $uploader): StoredFile
    {
        $category = $this->category($type);
        $uuid = (string) Str::uuid();
        $path = $shop
            ? "shops/{$shop->getKey()}/{$category->value}/{$uuid}/{$uuid}.pdf"
            : "documents/{$category->value}/{$uuid}/{$uuid}.pdf";
        $file = StoredFile::query()->create([
            'uuid' => $uuid,
            'shop_id' => $shop?->getKey(),
            'uploaded_by' => $uploader?->getKey(),
            'disk' => config('file-management.private_disk'),
            'path' => $path,
            'original_name' => $this->filename($type, $data),
            'filename' => "{$uuid}.pdf",
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size' => 0,
            'visibility' => 'private',
            'category' => $category,
            'metadata' => ['status' => 'queued'],
        ]);

        GeneratePdfJob::dispatch($file->getKey(), $type, $data)->afterCommit();

        return $file;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function render(string $type, array $data): string
    {
        $category = $this->category($type);
        $html = match ($category) {
            FileCategory::Invoice, FileCategory::Receipt => $this->renderTransactionDocument($type, $data),
            FileCategory::Report => $this->renderReport($data),
            default => throw new InvalidArgumentException('Unsupported PDF document type.'),
        };

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();
        $output = $dompdf->output();

        if (! str_starts_with($output, '%PDF-')) {
            throw new RuntimeException('PDF rendering did not produce a valid PDF document.');
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderTransactionDocument(string $title, array $data): string
    {
        $rows = [];
        foreach (array_slice($data['items'] ?? [], 0, 1000) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $rows[] = '<tr><td>'.$this->escape($item['description'] ?? '').'</td><td>'
                .$this->escape($item['quantity'] ?? '').'</td><td>'
                .$this->escape($item['unit_price'] ?? '').'</td><td>'
                .$this->escape($item['amount'] ?? '').'</td></tr>';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><style>'
            .'body{font-family:DejaVu Sans,sans-serif;font-size:12px;color:#222}h1{font-size:22px}'
            .'table{width:100%;border-collapse:collapse;margin-top:24px}th,td{border:1px solid #ccc;padding:8px;text-align:left}'
            .'.total{text-align:right;margin-top:24px;font-weight:bold}</style></head><body>'
            .'<h1>'.$this->escape(ucfirst($title)).'</h1>'
            .'<p>Number: '.$this->escape($data['number'] ?? '').'</p>'
            .'<p>Date: '.$this->escape($data['date'] ?? now()->toDateString()).'</p>'
            .'<p>Customer: '.$this->escape($data['customer_name'] ?? '').'</p>'
            .'<table><thead><tr><th>Description</th><th>Quantity</th><th>Unit price</th><th>Amount</th></tr></thead><tbody>'
            .implode('', $rows).'</tbody></table>'
            .'<p class="total">Total: '.$this->escape($data['total'] ?? '').'</p></body></html>';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderReport(array $data): string
    {
        $title = $this->escape($data['title'] ?? 'Report');
        $rows = [];
        foreach (array_slice($data['rows'] ?? [], 0, 5000) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $rows[] = '<tr>'.implode('', array_map(
                fn (mixed $value): string => '<td>'.$this->escape($value).'</td>',
                array_values($row),
            )).'</tr>';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><style>'
            .'body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#222}'
            .'table{width:100%;border-collapse:collapse;margin-top:20px}th,td{border:1px solid #ccc;padding:6px;text-align:left}'
            .'</style></head><body><h1>'.$title.'</h1><p>'.$this->escape($data['period'] ?? '').'</p>'
            .'<table><tbody>'.implode('', $rows).'</tbody></table></body></html>';
    }

    private function category(string $type): FileCategory
    {
        return match ($type) {
            'invoice' => FileCategory::Invoice,
            'receipt' => FileCategory::Receipt,
            'report' => FileCategory::Report,
            default => throw new InvalidArgumentException('PDF type must be invoice, receipt, or report.'),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function filename(string $type, array $data): string
    {
        $reference = isset($data['number']) && is_scalar($data['number'])
            ? '-'.Str::slug((string) $data['number'])
            : '';

        return Str::limit($type.$reference.'.pdf', 255, '');
    }

    private function escape(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
        }

        return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
