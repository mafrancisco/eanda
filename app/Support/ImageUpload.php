<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Re-encodes uploaded images with GD. This drops EXIF/metadata and any
 * payload appended to the file, and gives the file a random name.
 */
final class ImageUpload
{
    public static function store(UploadedFile $file, string $disk, string $directory, int $maxSide = 1200, string $field = 'image'): string
    {
        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($source === false) {
            throw ValidationException::withMessages([$field => __('The image could not be read.')]);
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $maxSide / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        imagepng($canvas, null, 6);
        $binary = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($canvas);

        $path = trim($directory, '/').'/'.Str::random(40).'.png';
        Storage::disk($disk)->put($path, $binary);

        return $path;
    }
}
