<?php

namespace App\Services;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImageWebpService
{
    /** @var array<int, string> */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'];

    /**
     * Store an uploaded image file as compressed WebP on the given disk.
     */
    public static function storeUploadedAsWebp(
        UploadedFile $file,
        string $directory,
        string $disk = 'public',
        ?string $filenameBase = null,
        int $quality = 82,
        int $maxDimension = 1920,
    ): string {
        $directory = trim($directory, '/');
        $base = $filenameBase ?: Str::random(40);
        $base = preg_replace('/\.[^.]+$/', '', $base) ?: Str::random(40);
        $targetPath = ($directory !== '' ? $directory.'/' : '').$base.'.webp';

        $realPath = $file->getRealPath();
        $raw = $realPath ? @file_get_contents($realPath) : false;
        $orientation = $realPath ? self::readExifOrientation($realPath) : 1;

        if ($raw !== false) {
            $converted = self::convertRawBytesToWebp($raw, $targetPath, $disk, $quality, $maxDimension, $orientation);
            if ($converted !== null) {
                return $converted;
            }
        }

        // Fallback to standard storage if GD fails to decode
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');

        return $file->storeAs($directory, $base.'.'.$ext, $disk);
    }

    /**
     * Convert an existing image file stored on a Laravel disk to WebP.
     */
    public static function convertStoredImageToWebp(
        string $relativePath,
        string $disk = 'public',
        int $quality = 82,
        int $maxDimension = 1920,
        bool $deleteOriginal = true,
    ): ?string {
        $relativePath = ltrim($relativePath, '/');
        if ($relativePath === '' || ! Storage::disk($disk)->exists($relativePath)) {
            return null;
        }

        $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        if (! in_array($ext, self::IMAGE_EXTENSIONS, true)) {
            return null;
        }

        if ($ext === 'webp') {
            return $relativePath;
        }

        $fullPath = Storage::disk($disk)->path($relativePath);
        $raw = Storage::disk($disk)->get($relativePath);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $orientation = self::readExifOrientation($fullPath);
        $targetPath = preg_replace('/\.[^.]+$/', '', $relativePath).'.webp';

        $converted = self::convertRawBytesToWebp($raw, $targetPath, $disk, $quality, $maxDimension, $orientation);
        if ($converted === null) {
            return null;
        }

        if ($deleteOriginal && $converted !== $relativePath && Storage::disk($disk)->exists($relativePath)) {
            Storage::disk($disk)->delete($relativePath);
        }

        return $converted;
    }

    /**
     * Convert raw image bytes into a resized/compressed WebP file on the target disk.
     */
    public static function convertRawBytesToWebp(
        string $rawBytes,
        string $targetRelativePath,
        string $disk = 'public',
        int $quality = 82,
        int $maxDimension = 1920,
        int $orientation = 1,
    ): ?string {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            return null;
        }

        $gd = @imagecreatefromstring($rawBytes);
        if (! $gd instanceof GdImage) {
            return null;
        }

        $oriented = ParticipantPhotoService::applyOrientation($gd, $orientation);
        if ($oriented !== $gd) {
            imagedestroy($gd);
            $gd = $oriented;
        }

        $resized = self::resizeIfNeeded($gd, $maxDimension);
        if ($resized !== $gd) {
            imagedestroy($gd);
            $gd = $resized;
        }

        if (! imageistruecolor($gd)) {
            imagepalettetotruecolor($gd);
        }
        imagealphablending($gd, false);
        imagesavealpha($gd, true);

        ob_start();
        $ok = imagewebp($gd, null, $quality);
        $webpBytes = ob_get_clean();
        imagedestroy($gd);

        if (! $ok || ! is_string($webpBytes) || $webpBytes === '') {
            return null;
        }

        $targetRelativePath = ltrim($targetRelativePath, '/');
        Storage::disk($disk)->put($targetRelativePath, $webpBytes);

        return $targetRelativePath;
    }

    /**
     * Read EXIF orientation safely from an image file path.
     */
    public static function readExifOrientation(string $fullPath): int
    {
        if (! function_exists('exif_read_data') || ! is_file($fullPath) || ! is_readable($fullPath)) {
            return 1;
        }

        $exif = @exif_read_data($fullPath);

        return (is_array($exif) && ! empty($exif['Orientation'])) ? (int) $exif['Orientation'] : 1;
    }

    private static function resizeIfNeeded(GdImage $gd, int $maxDimension): GdImage
    {
        if ($maxDimension <= 0) {
            return $gd;
        }

        $width = imagesx($gd);
        $height = imagesy($gd);

        if ($width <= $maxDimension && $height <= $maxDimension) {
            return $gd;
        }

        if ($width >= $height) {
            $newWidth = $maxDimension;
            $newHeight = max(1, (int) round($height * ($maxDimension / $width)));
        } else {
            $newHeight = $maxDimension;
            $newWidth = max(1, (int) round($width * ($maxDimension / $height)));
        }

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if (! $canvas instanceof GdImage) {
            return $gd;
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, $newWidth, $newHeight, $transparent);

        imagecopyresampled($canvas, $gd, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $canvas;
    }
}
