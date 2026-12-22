<?php

namespace App\Support;

use App\Models\Organization;
use Illuminate\Support\Facades\Storage;

/**
 * Square favicon and home-screen icons for the business. They come from the icon the administrator
 * uploaded in Settings, or from the logo when there is no icon. Empty margins are trimmed first, then
 * the picture is fitted inside a square on a transparent background, never stretched or cropped. Each
 * size is made once and kept on the public disk. A new upload has a new random file name, so the
 * icons are named after it and never go stale.
 */
final class BrandIcon
{
    /** Sizes served: browser tab, Apple home screen, Android home screen and its large version. */
    public const SIZES = [32, 180, 192, 512];

    /** The share of the square the picture may fill. The rest is breathing room. */
    private const FILL = 0.9;

    /** The picture the icons are made from: the dedicated icon first, then the logo. */
    public static function source(Organization $organization): ?string
    {
        return $organization->icon_path ?? $organization->logo_path;
    }

    /** Where the icon of a size lives, or null when the business has no usable picture. */
    public static function path(Organization $organization, int $size): ?string
    {
        $source = self::source($organization);
        if (! in_array($size, self::SIZES, true) || $source === null) {
            return null;
        }

        $path = 'brand/icons/'.md5($source)."-{$size}.png";
        if (Storage::disk('public')->exists($path)) {
            return $path;
        }

        return self::make($organization, $size, $path) ? $path : null;
    }

    /** Deletes the icons made from a picture that has been replaced or removed. */
    public static function forget(?string $source): void
    {
        if ($source === null) {
            return;
        }

        foreach (self::SIZES as $size) {
            Storage::disk('public')->delete('brand/icons/'.md5($source)."-{$size}.png");
        }
    }

    /** Changes with the logo, so browsers fetch the new icon instead of the cached one. */
    public static function version(Organization $organization): ?string
    {
        $source = self::source($organization);

        return $source === null ? null : substr(md5($source), 0, 10);
    }

    /** Cuts away fully transparent margins. An image with none, or nothing but margin, comes back as it was. */
    private static function trim(\GdImage $image): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $visible = fn (int $x, int $y): bool => ((imagecolorat($image, $x, $y) >> 24) & 0x7F) < 120;

        $top = null;
        for ($y = 0; $y < $height && $top === null; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($visible($x, $y)) {
                    $top = $y;
                    break;
                }
            }
        }
        if ($top === null) {
            return $image;
        }

        $bottom = $top;
        for ($y = $height - 1; $y > $top; $y--) {
            for ($x = 0; $x < $width; $x++) {
                if ($visible($x, $y)) {
                    $bottom = $y;
                    break 2;
                }
            }
        }

        $left = $width;
        $right = 0;
        for ($y = $top; $y <= $bottom; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($visible($x, $y)) {
                    $left = min($left, $x);
                    break;
                }
            }
            for ($x = $width - 1; $x >= 0; $x--) {
                if ($visible($x, $y)) {
                    $right = max($right, $x);
                    break;
                }
            }
        }

        if ($left === 0 && $top === 0 && $right === $width - 1 && $bottom === $height - 1) {
            return $image;
        }

        $cropped = imagecrop($image, ['x' => $left, 'y' => $top, 'width' => $right - $left + 1, 'height' => $bottom - $top + 1]);
        if ($cropped === false) {
            return $image;
        }
        imagedestroy($image);

        return $cropped;
    }

    private static function make(Organization $organization, int $size, string $target): bool
    {
        $disk = Storage::disk('public');
        $from = self::source($organization);
        if ($from === null || ! $disk->exists($from)) {
            return false;
        }

        $source = @imagecreatefromstring((string) $disk->get($from));
        if ($source === false) {
            return false;
        }

        // A logo often sits in a wide empty frame. Trimming it lets the mark fill the icon.
        $source = self::trim($source);

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(($size * self::FILL) / $width, ($size * self::FILL) / $height);
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $side = max(1, $size);
        $canvas = imagecreatetruecolor($side, $side);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagecopyresampled($canvas, $source, intdiv($size - $newWidth, 2), intdiv($size - $newHeight, 2), 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        imagepng($canvas, null, 9);
        $binary = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($canvas);

        return (bool) $disk->put($target, $binary);
    }
}
