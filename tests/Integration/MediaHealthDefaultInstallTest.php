<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Capell\MediaLibrary\Actions\DashboardReports\BuildMediaHealthQueryAction;
use Capell\MediaLibrary\Actions\DashboardReports\BuildMediaHealthTotalsAction;
use Capell\MediaLibrary\Enums\MediaHealthIssue;
use Capell\MediaLibrary\Filament\Pages\Tables\MediaHealthTable;
use Capell\MediaLibrary\Models\CuratorMedia;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    Cache::flush();
});

function defaultInstallMedia(string $name): int
{
    return DB::table('curator')->insertGetId([
        'disk' => 'public', 'directory' => 'media', 'visibility' => 'public', 'name' => $name,
        'path' => 'media/' . $name . '.jpg', 'width' => 8, 'height' => 8, 'size' => 10, 'type' => 'image/jpeg',
        'ext' => 'jpg', 'alt' => 'Described', 'created_at' => now(), 'updated_at' => now()->subDays(200),
    ]);
}

test('without any configuration the unused filter lists what the header counted, and a used picture names its page', function (): void {
    $onPage = defaultInstallMedia('on-a-page');
    $nowhere = defaultInstallMedia('nowhere');
    $page = Page::factory()->create();
    DB::table(TableName::resolve('pages'))->where('id', $page->getKey())
        ->update(['meta' => json_encode(['image_id' => $onPage], JSON_THROW_ON_ERROR)]);
    $this->artisan('capell:media-rebuild-structured-usage')->assertSuccessful();

    $livewire = Mockery::mock(HasTable::class);
    $livewire->shouldReceive('makeFilamentTranslatableContentDriver')->andReturn(null);
    $filtered = BuildMediaHealthQueryAction::run(null, false);
    MediaHealthTable::configure(Table::make($livewire))->getFilters()['media_health_issue']->apply($filtered, ['value' => 'unused']);

    expect($filtered->pluck('id')->all())->toBe([$nowhere])
        ->and(BuildMediaHealthTotalsAction::run(null, false)->forIssue(MediaHealthIssue::Unused))->toBe(1)
        ->and(MediaHealthTable::emptyStateHeading('unused'))->toBe(MediaHealthTable::emptyStateHeading(null))
        ->and(MediaHealthTable::usageBreakdownContent(CuratorMedia::query()->findOrFail($onPage))->toHtml())
        ->toContain('#' . $page->getKey());
});
