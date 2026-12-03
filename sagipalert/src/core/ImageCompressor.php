<?php

namespace SagipAlert\Core;

use RuntimeException;

final class ImageCompressor
{
    public static function compress(array $upload, string $destination, int $maxBytes = 2_000_000): array
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Photo upload failed');
        }

        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $info = getimagesize($upload['tmp_name'] ?? '');
        if ($info === false) {
            throw new RuntimeException('The uploaded photo is not a valid image');
        }

        $mime = (string) ($info['mime'] ?? '');
        if (!isset($allowed[$mime])) {
            throw new RuntimeException('Only JPEG, PNG, or WebP photos are allowed');
        }
        if (($upload['size'] ?? 0) > 10_000_000) {
            throw new RuntimeException('Photo exceeds the 10 MB upload limit');
        }
        if (!extension_loaded('gd')) {
            throw new RuntimeException('Image compression is unavailable on this server');
        }

        $source = match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($upload['tmp_name']),
            'image/png' => imagecreatefrompng($upload['tmp_name']),
            'image/webp' => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($upload['tmp_name']) : false,
        };
        if ($source === false) {
            throw new RuntimeException('Unable to process photo');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, 1600 / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        $extension = $allowed[$mime];
        $temp = $destination . '.' . $extension;
        if ($extension === 'png') {
            imagepng($canvas, $temp, 7);
        } elseif ($extension === 'webp') {
            imagewebp($canvas, $temp, 78);
        } else {
            imagejpeg($canvas, $temp, 78);
        }

        imagedestroy($source);
        imagedestroy($canvas);

        if (!is_file($temp)) {
            throw new RuntimeException('Unable to save compressed photo');
        }

        $size = (int) filesize($temp);
        if ($size > $maxBytes) {
            @unlink($temp);
            throw new RuntimeException('Compressed photo is too large');
        }

        return [
            'path' => $temp,
            'size' => $size,
            'mime' => $mime,
            'width' => $newWidth,
            'height' => $newHeight,
        ];
    }
}
