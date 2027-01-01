<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Observers;

use Awcodes\Curator\Models\Media;
use Awcodes\Curator\Observers\MediaObserver;
use Capell\MediaLibrary\Models\CuratorMedia;
use Override;

/**
 * A picture that is removed from the library can be restored, so its file waits with it. Without the file a restored
 * picture would be an empty frame. The file goes when the record goes for good.
 */
final class KeepFileUntilRemovedForGood extends MediaObserver
{
    #[Override]
    public function deleted(Media $media): void
    {
        if ($media instanceof CuratorMedia && ! $media->isForceDeleting()) {
            return;
        }

        parent::deleted($media);
    }
}
