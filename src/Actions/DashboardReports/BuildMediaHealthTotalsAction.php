<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Actions\DashboardReports;

use Capell\MediaLibrary\Data\MediaHealthTotalsData;
use Capell\MediaLibrary\Enums\MediaHealthIssue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use stdClass;

/**
 * Counts how many media records carry each health issue.
 *
 * Totals overlap: a record with three issues counts once towards each of them,
 * which is what makes "fix the badge you can see" insufficient on its own.
 *
 * @method static MediaHealthTotalsData run(array<int, array{table: string, column: string}>|null $ownerForeignKeys = null, bool $useCache = true)
 */
final class BuildMediaHealthTotalsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<int, array{table: string, column: string}>|null  $ownerForeignKeys
     */
    public function handle(?array $ownerForeignKeys = null, bool $useCache = true): MediaHealthTotalsData
    {
        // Counted by the database in one go: the page asks on every click, and a large library does not fit in memory.
        $columns = array_map(static fn (MediaHealthIssue $issue): string => $issue->flagColumn(), MediaHealthIssue::all());
        $counts = DB::query()
            ->fromSub(BuildMediaHealthQueryAction::run($ownerForeignKeys, $useCache)->toBase(), 'media_health')
            ->select($columns)
            ->selectRaw('count(*) as record_total')
            ->groupBy($columns)
            ->get();
        $issueTotals = [];

        foreach (MediaHealthIssue::all() as $issue) {
            $issueTotals[$issue->value] = $this->total($counts->where($issue->flagColumn(), 1));
        }

        return new MediaHealthTotalsData($issueTotals, $this->total($counts));
    }

    /** @param  Collection<int, stdClass>  $counts */
    private function total(Collection $counts): int
    {
        $total = $counts->sum('record_total');

        return is_numeric($total) ? (int) $total : 0;
    }
}
