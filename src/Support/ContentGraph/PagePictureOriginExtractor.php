<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support\ContentGraph;

use Capell\Core\Contracts\ContentGraph\ContentGraphExtractor;
use Capell\Core\Data\ContentGraph\ContentGraphEdgeCollectionData;
use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Model;

/** Core makes the edges of a page anew when it is saved, so it asks for these again. */
final class PagePictureOriginExtractor implements ContentGraphExtractor
{
    public static function sourceModel(): string
    {
        return Page::class;
    }

    public function extract(Model $model): ContentGraphEdgeCollectionData
    {
        $key = $model->getKey();

        return is_numeric($key)
            ? PictureOriginEdges::of($model::class, $model->getTable(), (int) $key)
            : ContentGraphEdgeCollectionData::make([]);
    }
}
