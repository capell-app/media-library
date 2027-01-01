<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support\ContentGraph;

use Capell\Core\Data\ContentGraph\ContentGraphEdgeCollectionData;
use Capell\Core\Data\ContentGraph\ContentGraphEdgeData;
use Capell\Core\Data\ContentGraph\ContentGraphNodeData;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeKind;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeStrength;
use Capell\Core\Models\Media;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\MediaLibrary\Actions\Usage\SyncStructuredMediaUsageAction;
use Capell\MediaLibrary\MediaLibraryServiceProvider;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\CuratorMediaSiteListConstraint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Tells Media where its pictures are used. A record shows the library's copy of a picture, and Media only knows the
 * picture itself, so each record that shows a copy is recorded as a user of the original.
 */
final class PictureOriginEdges
{
    /** @param  class-string<Model>  $source */
    public static function of(string $source, string $table, int $id): ContentGraphEdgeCollectionData
    {
        $usages = SyncStructuredMediaUsageAction::table();

        if (! CuratorMediaSiteListConstraint::knowsOrigins() || ! resolve(RuntimeSchemaState::class)->hasTable($usages)) {
            return ContentGraphEdgeCollectionData::make([]);
        }

        $copies = new CuratorMedia()->getTable();
        $edges = [];

        foreach (DB::table($usages)
            ->join($copies, $copies . '.id', '=', $usages . '.media_id')
            ->where($usages . '.source_table', $table)
            ->where($usages . '.source_id', $id)
            ->whereNotNull($copies . '.' . CuratorMedia::ORIGIN)
            ->distinct()
            ->get([$copies . '.' . CuratorMedia::ORIGIN . ' as origin', $usages . '.site_id as site']) as $use) {
            ['origin' => $origin, 'site' => $site] = get_object_vars($use);

            if (is_numeric($origin)) {
                $edges[] = new ContentGraphEdgeData(
                    source: ContentGraphNodeData::fromModelIdentity($source, $id),
                    target: ContentGraphNodeData::fromModelIdentity(Media::class, (int) $origin),
                    kind: ContentGraphEdgeKind::UsesMedia,
                    strength: ContentGraphEdgeStrength::Strong,
                    sourcePackage: MediaLibraryServiceProvider::$packageName,
                    siteId: is_numeric($site) ? (int) $site : null,
                );
            }
        }

        return ContentGraphEdgeCollectionData::make($edges);
    }
}
