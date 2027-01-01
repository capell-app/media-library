<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Actions;

use Capell\Core\Models\Media;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\FileNameTurn;
use Capell\MediaLibrary\Support\MediaPicture;
use Capell\MediaLibrary\Support\PictureInMedia;
use Capell\MediaLibrary\Support\SvgContentDetector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * Makes the library's own copy of a picture in Media, or finds the one that was made before. A second row on the same
 * file would not do: removing the picture in Media for good would take the file from the page.
 *
 * Whoever calls this has asked whether the person may use the picture (see MediaPicture::offered()).
 *
 * @method static CuratorMedia run(Media $picture, string $disk, ?string $directory, string $visibility)
 */
final class CopyMediaPictureAction
{
    use AsFake;
    use AsObject;

    public static function lockName(Media $picture): string
    {
        return 'capell-media-library.copy.' . $picture->id;
    }

    public function handle(Media $picture, string $disk, ?string $directory, string $visibility): CuratorMedia
    {
        // Two people who choose the same picture at once get one copy.
        $lock = Cache::lock(self::lockName($picture), 120);
        $lock->block(20);

        try {
            return $this->copy($picture, $disk, $directory, $visibility);
        } finally {
            $lock->release();
        }
    }

    private function copy(Media $picture, string $disk, ?string $directory, string $visibility): CuratorMedia
    {
        $file = tmpfile();
        throw_if($file === false, RuntimeException::class, 'No temporary file could be opened.');

        try {
            [$local, $checksum] = PictureInMedia::readInto($picture, $file);

            return $this->earlierCopy($picture, $checksum, $disk, $directory, $visibility)
                ?? $this->store($picture, $file, $local, $checksum, $disk, $directory, $visibility);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    /** A copy that still shows an older file, because it could not be renewed or has a file of its own, is not used again. */
    private function earlierCopy(Media $picture, string $checksum, string $disk, ?string $directory, string $visibility): ?CuratorMedia
    {
        return CuratorMedia::query()
            ->where(CuratorMedia::ORIGIN, $picture->id)
            ->where(CuratorMedia::ORIGIN_CHECKSUM, $checksum)
            ->where('disk', $disk)
            ->where('directory', $directory)
            ->where('visibility', $visibility)
            ->oldest('id')
            ->get()
            ->first(static fn (CuratorMedia $copy): bool => Storage::disk($copy->disk)->exists($copy->path));
    }

    /** @param  resource  $file */
    private function store(Media $picture, $file, string $local, string $checksum, string $disk, ?string $directory, string $visibility): CuratorMedia
    {
        $extension = strtolower(pathinfo($picture->file_name, PATHINFO_EXTENSION));
        $isDrawing = SvgContentDetector::declaresSvg($picture->getMimeType(), $extension);
        $dimensions = PictureInMedia::dimensions($picture, $local, $isDrawing);
        $slug = Str::slug($picture->name);
        $wanted = $slug === '' ? 'picture' : $slug;
        $storage = Storage::disk($disk);
        rewind($file);

        [$name, $path] = FileNameTurn::during($wanted, static function () use ($wanted, $disk, $directory, $extension, $storage, $file, $visibility): array {
            $name = CuratorMedia::uniqueName($disk, $directory, $wanted, $extension);
            $path = ($directory === null ? '' : $directory . '/') . $name . '.' . $extension;

            try {
                throw_unless(
                    (new RestrictMediaWriteAction)->handle(static fn (): bool => $storage->writeStream($path, $file, ['visibility' => $visibility])),
                    RuntimeException::class,
                    'The copy of the picture could not be stored.',
                );
            } catch (Throwable $throwable) {
                $storage->delete($path);

                throw $throwable;
            }

            return [$name, $path];
        });

        try {
            $words = MediaPicture::words($picture);
            $copy = new CuratorMedia;
            $copy->forceFill([
                'disk' => $disk,
                'directory' => $directory,
                'visibility' => $visibility,
                'name' => $name,
                'path' => $path,
                'width' => $dimensions[0] ?? $picture->getWidth(),
                'height' => $dimensions[1] ?? $picture->getHeight(),
                'size' => (int) filesize($local),
                'type' => $picture->getMimeType(),
                'ext' => $extension,
                'alt' => $words->decorative || $words->alt === null ? null : mb_substr($words->alt, 0, 255),
                'title' => mb_substr($picture->name, 0, 255),
                'caption' => $words->caption,
                'exif' => $words->credit === null ? null : ['copyright' => $words->credit],
                CuratorMedia::ORIGIN => $picture->id,
                CuratorMedia::ORIGIN_SITE => MediaPicture::owner($picture)?->id,
                CuratorMedia::ORIGIN_CHECKSUM => $checksum,
            ]);

            $focus = $picture->getFocalPoint();

            if ($focus !== ['x' => 50, 'y' => 50]) {
                $copy->setFocalPoint($focus['x'], $focus['y']);
            }

            $copy->save();
        } catch (Throwable $throwable) {
            $storage->delete($path);

            throw $throwable;
        }

        // A drawing that cannot be made safe loses its file when the row is made.
        if (! $storage->exists($path)) {
            $copy->forceDelete();

            throw new RuntimeException(sprintf('The drawing of picture %d in Media could not be made safe.', $picture->id));
        }

        return $copy;
    }
}
