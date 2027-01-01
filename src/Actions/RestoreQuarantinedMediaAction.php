<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Actions;

use Capell\MediaLibrary\Data\RestoreQuarantinedMediaResult;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\MediaHealthAuthorization;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Brings files back from quarantine. One whose file is no longer in storage stays there, because it would come back as
 * a broken picture.
 *
 * @method static RestoreQuarantinedMediaResult run(Authenticatable|null $actor, array<int, int|string> $mediaIds)
 */
final class RestoreQuarantinedMediaAction
{
    use AsFake;
    use AsObject;

    /** @param  array<int, int|string>  $mediaIds */
    public function handle(?Authenticatable $actor, array $mediaIds): RestoreQuarantinedMediaResult
    {
        MediaHealthAuthorization::authorizeOrphanMediaDeletion($actor);

        $restored = 0;
        $withoutFile = 0;

        foreach (CuratorMedia::onlyTrashed()->whereKey($mediaIds)->get() as $media) {
            if (! $this->fileIsThere($media)) {
                $withoutFile++;

                continue;
            }

            $restored += DB::transaction(static function () use ($media): int {
                $stored = CuratorMedia::onlyTrashed()->whereKey($media->getKey())->lockForUpdate()->first();

                return $stored instanceof CuratorMedia && $stored->restore() ? 1 : 0;
            });
        }

        return new RestoreQuarantinedMediaResult($restored, $withoutFile);
    }

    private function fileIsThere(CuratorMedia $media): bool
    {
        try {
            return Storage::disk($media->disk)->exists($media->path);
        } catch (Throwable) {
            return false;
        }
    }
}
