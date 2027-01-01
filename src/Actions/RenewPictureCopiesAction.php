<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Actions;

use Awcodes\Curator\Facades\Glide;
use Capell\Core\Models\Media;
use Capell\MediaLibrary\Jobs\CalculateMediaChecksumJob;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\PictureInMedia;
use Capell\MediaLibrary\Support\SvgContentDetector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * Puts the new file of a picture that was replaced in Media into the copies that pages show. Each copy keeps its
 * number, name and address, so nothing on a page has to change. A copy that somebody gave a file of its own is left.
 *
 * @method static bool run(Media $picture)
 */
final class RenewPictureCopiesAction
{
    use AsFake;
    use AsObject;

    /** @return bool whether every copy shows the new file now; a copy that does not keeps its old one */
    public function handle(Media $picture): bool
    {
        $copies = static fn () => CuratorMedia::query()->withoutGlobalScopes()->where(CuratorMedia::ORIGIN, $picture->id);

        if (! $copies()->exists()) {
            return true;
        }

        $file = tmpfile();
        throw_if($file === false, RuntimeException::class, 'No temporary file could be opened.');
        $lock = Cache::lock(CopyMediaPictureAction::lockName($picture), 120);
        $complete = true;

        try {
            $lock->block(20);
            [$local, $checksum] = PictureInMedia::readInto($picture, $file);

            foreach ($copies()->where(CuratorMedia::ORIGIN_CHECKSUM, '!=', $checksum)->get() as $copy) {
                try {
                    $this->renew($picture, $copy, $local, $checksum);
                } catch (Throwable $throwable) {
                    report($throwable);
                    $complete = false;
                }
            }
        } finally {
            $lock->release();
            fclose($file);
        }

        return $complete;
    }

    private function renew(Media $picture, CuratorMedia $copy, string $local, string $checksum): void
    {
        $storage = Storage::disk($copy->disk);
        $before = $storage->get($copy->path);
        throw_unless(is_string($before), RuntimeException::class, sprintf('The file of copy %d is missing.', $copy->id));

        $isDrawing = SvgContentDetector::declaresSvg($picture->getMimeType(), $copy->ext);

        // A drawing is cleaned when it is copied, so its file never matches the original.
        if (! $isDrawing && hash('sha256', $before) !== $copy->getAttribute(CuratorMedia::ORIGIN_CHECKSUM)) {
            return;
        }

        $dimensions = PictureInMedia::dimensions($picture, $local, $isDrawing);
        // capell-security-scan: local-stream the temporary file that this action wrote
        $after = file_get_contents($local);
        throw_if($after === false, RuntimeException::class, 'The picture could not be read.');
        $after = $isDrawing ? SanitizeSvgUploadAction::run($after) : $after;
        $visibility = $copy->visibility === 'private' ? 'private' : 'public';
        $write = static fn (string $bytes): bool => (new RestrictMediaWriteAction)->handle(static fn (): bool => $storage->put($copy->path, $bytes, $visibility) !== false);

        try {
            throw_unless($write($after), RuntimeException::class, sprintf('The new file of copy %d could not be stored.', $copy->id));

            $copy->forceFill([
                'width' => $dimensions[0] ?? $picture->getWidth(),
                'height' => $dimensions[1] ?? $picture->getHeight(),
                'size' => strlen($after),
                CuratorMedia::ORIGIN_CHECKSUM => $checksum,
            ])->save();
        } catch (Throwable $throwable) {
            throw_unless($write($before), RuntimeException::class, sprintf('The old file of copy %d could not be put back.', $copy->id), 0, $throwable);

            throw $throwable;
        }

        Glide::getServer($copy->disk)->deleteCache($copy->path);
        dispatch(new CalculateMediaChecksumJob($copy->id));
    }
}
