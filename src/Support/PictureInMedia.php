<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support;

use Capell\Core\Models\Media;
use Capell\Core\Support\Media\VisitorMedia;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Reads the file of a picture in Media, if visitors may see it: what is read here ends up on a page. */
final class PictureInMedia
{
    /**
     * @param  resource  $file
     * @return array{0: string, 1: string} where the bytes are now, and their checksum
     */
    public static function readInto(Media $picture, $file): array
    {
        throw_unless(VisitorMedia::mayBeShown($picture) && $picture->isImage(), RuntimeException::class, 'Only a picture that visitors may see is copied.');

        $storage = Storage::disk($picture->disk);
        $path = $picture->getPathRelativeToRoot();
        $source = $storage->readStream($path);

        throw_unless(is_resource($source), RuntimeException::class, sprintf('The file of picture %d in Media is missing.', $picture->id));

        try {
            throw_if(self::isPrivateFile($storage, $path), RuntimeException::class, sprintf('The file of picture %d in Media is private.', $picture->id));
            throw_if(stream_copy_to_stream($source, $file) === false, RuntimeException::class, 'The picture could not be read.');
            fflush($file);
        } finally {
            fclose($source);
        }

        $local = stream_get_meta_data($file)['uri'] ?? '';
        $checksum = hash_file('sha256', $local);
        throw_if($checksum === false, RuntimeException::class, 'The picture could not be read.');

        return [$local, $checksum];
    }

    /** @return array{0: int, 1: int}|null the width and height, or null for a drawing, which has none of its own */
    public static function dimensions(Media $picture, string $local, bool $isDrawing): ?array
    {
        // capell-security-scan: local-stream the temporary file that the caller wrote
        $dimensions = getimagesize($local);

        throw_if($dimensions === false && ! $isDrawing, RuntimeException::class, sprintf('The file of picture %d in Media is not a picture.', $picture->id));

        return $dimensions === false ? null : [$dimensions[0], $dimensions[1]];
    }

    private static function isPrivateFile(FilesystemAdapter $storage, string $path): bool
    {
        try {
            return $storage->getVisibility($path) === 'private';
        } catch (Throwable) {
            // Some cloud disks keep no such setting for a single file. The disk itself is public.
            return false;
        }
    }
}
