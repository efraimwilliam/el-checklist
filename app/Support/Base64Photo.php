<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Foto dari aplikasi HP dikirim base64 di JSON (badan multipart tidak bisa ditandatangani gateway). Diubah jadi berkas unggahan
 * biasa supaya validasi dan pengolahan ulang (PhotoReencoder, layanan foto) sama dengan web. Harus gambar sungguhan, maks. 8 MB.
 */
final class Base64Photo
{
    private const MAX_BYTES = 8 * 1024 * 1024;

    /** @throws ValidationException */
    public static function toUpload(string $base64, string $field = 'photo'): UploadedFile
    {
        $bytes = base64_decode(Str::after($base64, 'base64,'), true);
        $info = $bytes !== false && strlen($bytes) <= self::MAX_BYTES ? @getimagesizefromstring($bytes) : false;
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages([$field => __('Gunakan foto JPG, PNG, atau WebP (maksimal 8 MB).')]);
        }

        $path = tempnam(sys_get_temp_dir(), 'foto');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'foto.jpg', image_type_to_mime_type($info[2]), null, true);
    }
}
