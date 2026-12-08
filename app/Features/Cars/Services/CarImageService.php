<?php

namespace App\Features\Cars\Services;

use App\Models\Car;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Stores one optional vehicle image per car in S3-compatible object storage.
 *
 * Ordering guarantees that an existing image is never lost:
 *  1. upload the new object under a fresh, generated key
 *  2. save the new key in the database
 *  3. only then delete the previous object (best effort)
 * If step 1 or 2 fails, the old image and its database reference stay untouched.
 */
class CarImageService
{
    /** Content-sniffed MIME type => file extension used in the object key. */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function replace(Car $car, UploadedFile $file): Car
    {
        $mime = $file->getMimeType();
        $extension = self::EXTENSIONS[$mime] ?? null;

        if ($extension === null) {
            throw new BusinessException('Desteklenmeyen görsel türü.', 422);
        }

        // Key is generated server-side; the client file name is never used.
        $newKey = sprintf('cars/%d/%s.%s', $car->id, Str::uuid(), $extension);
        $oldKey = $car->image_path;

        $stream = fopen($file->getRealPath(), 'rb');

        try {
            $this->disk()->put($newKey, $stream, ['mimetype' => $mime, 'visibility' => 'private']);
        } catch (Throwable $e) {
            Log::error('Vehicle image upload to object storage failed', [
                'car_id' => $car->id,
                'exception' => $e::class,
            ]);

            throw new BusinessException('Görsel depolama servisine şu an ulaşılamıyor.', 503);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        try {
            $car->image_path = $newKey;
            $car->save();
        } catch (Throwable $e) {
            // Roll back the orphaned new object; the old image is still referenced.
            $car->image_path = $oldKey;
            $this->deleteObject($newKey);

            throw $e;
        }

        $this->deleteObject($oldKey);

        return $car;
    }

    public function remove(Car $car): Car
    {
        $oldKey = $car->image_path;

        if ($oldKey === null) {
            return $car;
        }

        $car->image_path = null;
        $car->save();

        $this->deleteObject($oldKey);

        return $car;
    }

    /** Deletes an object, logging (not throwing) on failure so a leftover never breaks a request. */
    public function deleteObject(?string $key): void
    {
        if ($key === null || $key === '') {
            return;
        }

        try {
            $this->disk()->delete($key);
        } catch (Throwable $e) {
            Log::warning('Vehicle image object cleanup failed', [
                'object_key' => $key,
                'exception' => $e::class,
            ]);
        }
    }

    public function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.vehicle_image_disk'));
    }
}
