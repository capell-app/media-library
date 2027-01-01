<?php

declare(strict_types=1);

use Capell\MediaLibrary\Actions\DashboardReports\BuildMediaHealthQueryAction;
use Capell\MediaLibrary\Data\MediaHealthIssuesData;
use Capell\MediaLibrary\Filament\Pages\Tables\MediaHealthTable;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Tests\Fixtures\TestCuratorOwner;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    Cache::flush();
});

function healthDocument(string $file, string $type): int
{
    return DB::table('curator')->insertGetId([
        'disk' => 'public', 'directory' => 'media', 'visibility' => 'public', 'name' => pathinfo($file, PATHINFO_FILENAME),
        'path' => 'media/' . $file, 'size' => 10, 'type' => $type, 'ext' => pathinfo($file, PATHINFO_EXTENSION),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

test('a document is not reported as a picture without a description', function (): void {
    $picture = healthDocument('shop.jpg', 'image/jpeg');
    $usedDocument = healthDocument('prices.pdf', 'application/pdf');
    $unusedDocument = healthDocument('old-prices.pdf', 'application/pdf');
    TestCuratorOwner::query()->create(['name' => 'Shop', 'image_id' => $picture]);
    TestCuratorOwner::query()->create(['name' => 'Prices', 'image_id' => $usedDocument]);

    $records = BuildMediaHealthQueryAction::run(null, false)->get()->keyBy('id');
    $livewire = Mockery::mock(HasTable::class);
    $livewire->shouldReceive('makeFilamentTranslatableContentDriver')->andReturn(null);
    $withoutDescription = BuildMediaHealthQueryAction::run(null, false);
    MediaHealthTable::configure(Table::make($livewire))->getFilters()['media_health_issue']->apply($withoutDescription, ['value' => 'missing_alt']);

    expect($records->keys()->sort()->values()->all())->toBe([$picture, $unusedDocument])
        ->and($records->map(static fn (CuratorMedia $media): array => MediaHealthIssuesData::fromRecord($media)->values())->all())
        ->toEqual([$picture => ['missing_alt'], $unusedDocument => ['unused']])
        ->and($withoutDescription->pluck('id')->all())->toBe([$picture]);
});
