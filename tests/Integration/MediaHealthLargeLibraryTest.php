<?php

declare(strict_types=1);

use Capell\MediaLibrary\Actions\DashboardReports\BuildMediaHealthQueryAction;
use Capell\MediaLibrary\Actions\DashboardReports\BuildMediaHealthTotalsAction;
use Capell\MediaLibrary\Enums\MediaHealthIssue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

test('media health stays within what a database accepts in one statement when the library holds thousands of files', function (): void {
    Cache::flush();
    $files = 3000;

    foreach (array_chunk(range(1, $files), 100) as $numbers) {
        DB::table('curator')->insert(array_map(static fn (int $number): array => [
            'disk' => 'public', 'directory' => 'media', 'visibility' => 'public', 'name' => 'photo-' . $number,
            'path' => 'media/photo-' . $number . '.jpg', 'size' => 10, 'type' => 'image/jpeg', 'ext' => 'jpg',
            'created_at' => now(), 'updated_at' => now(),
        ], $numbers));
    }

    // SQLite takes 32,766 values in one statement, MySQL and PostgreSQL 65,535.
    expect(count(BuildMediaHealthQueryAction::run()->getBindings()))->toBeLessThan(32_766)
        ->and(BuildMediaHealthTotalsAction::run()->forIssue(MediaHealthIssue::MissingAlt))->toBe($files)
        ->and(BuildMediaHealthQueryAction::run()->limit(25)->get())->toHaveCount(25);
});
