<?php

namespace App\Services;

use App\Models\Photo;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Re-encodes uploads with GD. Re-encoding drops every metadata block (EXIF, GPS, XMP),
 * so a photo taken with location services on never leaks where it was taken.
 */
class PhotoProcessor
{
    public function store(User $user, UploadedFile $file): Photo
    {
        $source = $this->load($file);
        $source = $this->applyOrientation($source, $file);

        $disk = config('frinder.photos.disk');
        $dir = "photos/{$user->id}";
        $name = Str::uuid()->toString();

        $paths = [];
        $fullSize = null;

        foreach (config('frinder.photos.sizes') as $size => $maxEdge) {
            $resized = $this->resize($source, $maxEdge);
            $paths[$size] = "{$dir}/{$name}_{$size}.jpg";

            if ($size === 'full') {
                $fullSize = [imagesx($resized), imagesy($resized)];
            }

            Storage::disk($disk)->put($paths[$size], $this->encode($resized), 'private');

            if ($resized !== $source) {
                imagedestroy($resized);
            }
        }

        $color = $this->averageColor($source);
        $hash = $this->differenceHash($source);
        imagedestroy($source);

        return $user->photos()->create([
            'disk' => $disk,
            'path' => $paths['full'],
            'medium_path' => $paths['medium'],
            'thumb_path' => $paths['thumb'],
            'width' => $fullSize[0],
            'height' => $fullSize[1],
            'placeholder_color' => $color,
            'dhash' => $hash,
            'position' => (int) $user->photos()->max('position') + 1,
            'status' => Photo::STATUS_PENDING,
        ]);
    }

    /** @return \GdImage */
    private function load(UploadedFile $file)
    {
        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if ($image === false) {
            throw ValidationException::withMessages(['image' => ['That file is not a readable image.']]);
        }

        return $image;
    }

    /** Phones store rotation in EXIF; bake it into the pixels before EXIF is discarded. */
    private function applyOrientation($image, UploadedFile $file)
    {
        if (! function_exists('exif_read_data') || $file->getMimeType() !== 'image/jpeg') {
            return $image;
        }

        $orientation = (int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1);

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        if ($rotated !== $image && $rotated !== false) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }

    private function resize($image, int $maxEdge)
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, $maxEdge / max($w, $h));

        if ($scale >= 1) {
            return $image;
        }

        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $canvas = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $canvas;
    }

    private function encode($image): string
    {
        // Flatten transparency onto white so PNG/WebP with alpha don't turn black.
        $w = imagesx($image);
        $h = imagesy($image);
        $flat = imagecreatetruecolor($w, $h);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, $w, $h);

        ob_start();
        imageinterlace($flat, true);
        imagejpeg($flat, null, 82);
        imagedestroy($flat);

        return (string) ob_get_clean();
    }

    /**
     * 64-bit difference hash: shrink to 9x8 greyscale and record whether each pixel is brighter
     * than its right-hand neighbour. Resizing and re-compressing a photo barely changes it, so the
     * same picture uploaded by two accounts gets the same hash. Flat images (no detail) return null.
     */
    private function differenceHash($image): ?string
    {
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $image, 0, 0, 0, 0, 9, 8, imagesx($image), imagesy($image));

        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            $previous = null;
            for ($x = 0; $x < 9; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $luma = 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
                if ($previous !== null) {
                    $bits .= $luma > $previous ? '1' : '0';
                }
                $previous = $luma;
            }
        }
        imagedestroy($small);

        $ones = substr_count($bits, '1');
        if ($ones < 4 || $ones > 60) {
            return null;
        }

        return implode('', array_map(fn ($nibble) => dechex(bindec($nibble)), str_split($bits, 4)));
    }

    private function averageColor($image): string
    {
        $pixel = imagecreatetruecolor(1, 1);
        imagecopyresampled($pixel, $image, 0, 0, 0, 0, 1, 1, imagesx($image), imagesy($image));
        $rgb = imagecolorat($pixel, 0, 0);
        imagedestroy($pixel);

        return sprintf('#%02X%02X%02X', ($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
    }
}
