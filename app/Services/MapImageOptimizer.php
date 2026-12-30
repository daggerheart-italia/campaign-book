<?php

namespace App\Services;

use GdImage;
use Illuminate\Validation\ValidationException;

class MapImageOptimizer
{
    /** Decoding takes about 4 bytes per pixel, so 160 MB at most. */
    public const MAX_PIXELS = 40_000_000;

    private const WEBP_QUALITY = 82;

    /**
     * Shrink a map image and convert it to WebP.
     *
     * @return string|null Path of the converted file, or null when the original should be kept.
     */
    public function optimize(string $sourcePath, string $targetPath): ?string
    {
        $info = @getimagesize($sourcePath);

        // GD would drop the animation of a GIF.
        if ($info === false || $info[2] === IMAGETYPE_GIF || ! function_exists('imagewebp')) {
            return null;
        }

        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages([
                'image' => 'L\'immagine ha troppi pixel (massimo '.(self::MAX_PIXELS / 1_000_000).' megapixel). Riducila e riprova.',
            ]);
        }

        $this->raiseMemoryLimit();
        $image = @imagecreatefromstring((string) file_get_contents($sourcePath));

        if ($image === false) {
            return null;
        }

        imagepalettetotruecolor($image);
        $angle = $this->rotationAngle($sourcePath, $info[2]);
        $maxDimension = max(1, (int) config('maps.max_dimension'));
        $mustShrink = max($info[0], $info[1]) > $maxDimension;

        if ($mustShrink) {
            $image = $this->shrink($image, $maxDimension);
        }

        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0) ?: $image;
        }

        imagesavealpha($image, true);

        if (! imagewebp($image, $targetPath, self::WEBP_QUALITY)) {
            return null;
        }

        clearstatcache(true, $targetPath);

        if (! $mustShrink && filesize($targetPath) >= filesize($sourcePath)) {
            return null;
        }

        return $targetPath;
    }

    private function shrink(GdImage $image, int $maxDimension): GdImage
    {
        $ratio = $maxDimension / max(imagesx($image), imagesy($image));
        $width = max(1, (int) round(imagesx($image) * $ratio));
        $height = max(1, (int) round(imagesy($image) * $ratio));

        $resized = imagecreatetruecolor($width, $height);
        imagealphablending($resized, false);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $resized;
    }

    /**
     * Photos keep their orientation in the EXIF data, which the conversion drops.
     */
    private function rotationAngle(string $path, int $type): int
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return 0;
        }

        $exif = @exif_read_data($path);

        return match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
    }

    private function raiseMemoryLimit(): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($limit > 0 && $limit < 256 * 1024 * 1024) {
            ini_set('memory_limit', '256M');
        }
    }
}
