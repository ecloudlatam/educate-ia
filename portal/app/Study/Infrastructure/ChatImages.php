<?php

namespace App\Study\Infrastructure;

use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

final class ChatImages
{
    private const MAX_DIMENSION = 1280;

    private const TARGET_IMAGE_BYTES = 393216;

    private const MAX_IMAGE_BYTES = 524288;

    private const MAX_TOTAL_BYTES = 1258291;

    public function encode(array $uploads): array
    {
        $images = [];
        $totalBytes = 0;

        foreach ($uploads as $upload) {
            if (! $upload instanceof TemporaryUploadedFile || ! $upload->isValid()) {
                throw ValidationException::withMessages(['chatImages' => 'Adjunto inválido.']);
            }
            $source = @imagecreatefromstring($upload->get());
            if (! $source) {
                throw ValidationException::withMessages(['chatImages' => 'No se pudo leer una imagen.']);
            }
            $scale = min(1, self::MAX_DIMENSION / max(imagesx($source), imagesy($source)));
            $width = max(1, (int) (imagesx($source) * $scale));
            $height = max(1, (int) (imagesy($source) * $scale));
            $output = imagecreatetruecolor($width, $height);
            imagefill($output, 0, 0, 0xFFFFFF);
            imagecopyresampled($output, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

            $bytes = $this->encodeJpeg($output, 78);
            if ($bytes !== false && strlen($bytes) > self::TARGET_IMAGE_BYTES) {
                $bytes = $this->encodeJpeg($output, 62);
            }

            unset($source, $output);

            if (! $bytes || strlen($bytes) > self::MAX_IMAGE_BYTES) {
                throw ValidationException::withMessages(['chatImages' => 'Reduce la resolución de la imagen.']);
            }

            $totalBytes += strlen($bytes);
            if ($totalBytes > self::MAX_TOTAL_BYTES) {
                throw ValidationException::withMessages(['chatImages' => 'Las imágenes adjuntas superan el tamaño total permitido.']);
            }

            $images[] = base64_encode($bytes);
        }

        return $images;
    }

    private function encodeJpeg(\GdImage $image, int $quality): string|false
    {
        ob_start();
        try {
            imagejpeg($image, null, $quality);

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
