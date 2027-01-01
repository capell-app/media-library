<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Listeners;

use Capell\Core\Models\Media;
use Capell\Core\Models\Translation;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\CuratorMediaSiteListConstraint;
use Capell\MediaLibrary\Support\MediaPicture;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A page can move to another site after its picture was copied. Once the picture is gone, its copies stay with the site
 * it had last, so that site is written down while the picture can still say it.
 */
final class RememberTheSiteOfAPicture
{
    public function deleting(Media $picture): void
    {
        if (! CuratorMediaSiteListConstraint::knowsOrigins()) {
            return;
        }

        $copies = DB::table((new CuratorMedia)->getTable())->where(CuratorMedia::ORIGIN, $picture->getKey());

        if (! $copies->exists()) {
            return;
        }

        // An owner in the bin still has its site. One that is gone says nothing new: the site stays as it was written.
        $owner = $picture->model()->withTrashed()->first();

        if (! $owner instanceof Model) {
            return;
        }

        $asked = (new Media)->setRelation('model', $owner->loadMissing(match (true) {
            $owner instanceof Translation => 'translatable.site',
            $owner->isRelation('site') => 'site',
            default => [],
        }));

        $copies->update([CuratorMedia::ORIGIN_SITE => MediaPicture::owner($asked)?->getKey()]);
    }
}
