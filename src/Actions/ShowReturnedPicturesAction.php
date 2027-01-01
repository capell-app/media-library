<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Actions;

use Capell\Frontend\Actions\RefreshStoredPublicPagesAction;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\MediaUsageReferenceChecker;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * A stored page remembers the pictures it shows, so one that was stored without a picture is not found when that
 * picture comes back. Every stored page is made again then, if something still uses the picture.
 */
final class ShowReturnedPicturesAction
{
    use AsFake;
    use AsObject;

    /** The package that shows pages to visitors is not required here. */
    private const string REFRESH_PAGES = RefreshStoredPublicPagesAction::class;

    /** @param  Collection<int, CuratorMedia>  $pictures */
    public function handle(Collection $pictures): void
    {
        if (! class_exists(self::REFRESH_PAGES)
            || resolve(MediaUsageReferenceChecker::class)->referencedMediaIds($pictures) === []) {
            return;
        }

        DB::afterCommit(static fn () => resolve(self::REFRESH_PAGES)->handle());
    }
}
