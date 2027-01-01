<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Listeners;

use Capell\MediaLibrary\Actions\ShowReturnedPicturesAction;
use Capell\MediaLibrary\Models\CuratorMedia;

/** What happens when a library picture is removed, and when visitors may see it again. */
final class FollowRemovalAndReturn
{
    public static function deleted(CuratorMedia $media): void
    {
        if (! $media->isForceDeleting()) {
            $media->rememberRemovalInUse();
        }
    }

    public static function restored(CuratorMedia $media): void
    {
        ShowReturnedPicturesAction::run(collect([$media]));
    }

    public static function updated(CuratorMedia $media): void
    {
        if ($media->wasChanged('visibility') && $media->getAttribute('visibility') === 'public') {
            ShowReturnedPicturesAction::run(collect([$media]));
        }
    }
}
