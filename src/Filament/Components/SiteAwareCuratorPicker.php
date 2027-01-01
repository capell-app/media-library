<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Filament\Components;

use Awcodes\Curator\Components\Forms\CuratorPicker;
use Capell\MediaLibrary\Support\NewMediaWithinReach;
use Closure;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Support\Arr;
use Override;

/**
 * Curator's picker with the site rule of the library list. Curator itself checks a chosen file against the field's
 * disk, folder and file types.
 */
final class SiteAwareCuratorPicker extends CuratorPicker
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // A file that is new to the record is asked about once more on save.
        $this->rule(static fn (CuratorPicker $component): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($component): void {
            if (NewMediaWithinReach::refused($value, $component->getPersistedMediaIds()) !== []) {
                $fail(trans('curator::views.picker.unavailable'));
            }
        });
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    #[Exposed]
    #[Override]
    public function updateState(array $arguments): void
    {
        $media = array_filter(Arr::wrap($arguments['media'] ?? []), is_array(...));
        $refused = NewMediaWithinReach::refused($media, $this->getPersistedMediaIds());

        $arguments['media'] = array_values(array_filter(
            $media,
            static fn (array $item): bool => array_intersect(NewMediaWithinReach::numbersOf($item), $refused) === [],
        ));

        parent::updateState($arguments);
    }
}
