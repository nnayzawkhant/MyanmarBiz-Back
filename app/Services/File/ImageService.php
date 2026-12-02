<?php

namespace App\Services\File;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ImageService
{
    /**
     * @return array{optimized_path: string, thumbnail_path: string|null, width?: int, height?: int}
     */
    public function optimizeAndCreateThumbnail(
        UploadedFile $file,
        string $disk,
        string $basePath,
        string $extension,
    ): array {
        $format = strtolower($extension);
        if (! extension_loaded('gd')) {
            Log::warning('GD is unavailable; retaining the original image without optimization or thumbnail.');

            return [
                'optimized_path' => "{$basePath}/original.{$format}",
                'thumbnail_path' => null,
            ];
        }

        $source = @imagecreatefromstring(file_get_contents($file->getRealPath()));
        if ($source === false) {
            throw new RuntimeException('The uploaded image could not be decoded.');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $optimized = $this->resize($source, $width, $height, 2000);
        $thumbnail = $this->resize($source, $width, $height, 400);
        $optimizedPath = "{$basePath}/optimized.{$format}";
        $thumbnailPath = "{$basePath}/thumbnail.{$format}";

        try {
            if (! Storage::disk($disk)->put($optimizedPath, $this->encode($optimized, $format))
                || ! Storage::disk($disk)->put($thumbnailPath, $this->encode($thumbnail, $format))) {
                throw new RuntimeException('Unable to store the optimized image files.');
            }
        } catch (\Throwable $exception) {
            Storage::disk($disk)->delete([$optimizedPath, $thumbnailPath]);
            imagedestroy($optimized);
            imagedestroy($thumbnail);
            imagedestroy($source);

            throw $exception;
        }

        imagedestroy($optimized);
        imagedestroy($thumbnail);
        imagedestroy($source);

        return [
            'optimized_path' => $optimizedPath,
            'thumbnail_path' => $thumbnailPath,
            'width' => $width,
            'height' => $height,
        ];
    }

    private function resize(\GdImage $source, int $width, int $height, int $maxDimension): \GdImage
    {
        $scale = min(1, $maxDimension / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $target;
    }

    private function encode(\GdImage $image, string $extension): string
    {
        ob_start();
        $success = match ($extension) {
            'jpg', 'jpeg' => imagejpeg($image, null, 82),
            'png' => imagepng($image, null, 8),
            'webp' => function_exists('imagewebp') && imagewebp($image, null, 82),
            default => false,
        };
        $contents = ob_get_clean();

        if (! $success || $contents === false) {
            throw new RuntimeException("Unable to optimize {$extension} image.");
        }

        return $contents;
    }
}
