<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support\ContentGraph;

use Capell\Core\Contracts\ContentGraph\ContentGraphExtractor;
use Capell\Core\Data\ContentGraph\ContentGraphEdgeCollectionData;
use Capell\Core\Models\Layout;
use Illuminate\Database\Eloquent\Model;

/** Core makes the edges of a layout anew when it is saved, so it asks for these again. */
final class LayoutPictureOriginExtractor implements ContentGraphExtractor
{
    public static function sourceModel(): string
    {
        return Layout::class;
    }

    public function extract(Model $model): ContentGraphEdgeCollectionData
    {
        $key = $model->getKey();

        return is_numeric($key)
            ? PictureOriginEdges::of($model::class, $model->getTable(), (int) $key)
            : ContentGraphEdgeCollectionData::make([]);
    }
}
