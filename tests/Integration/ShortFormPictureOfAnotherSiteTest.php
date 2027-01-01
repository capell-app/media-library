<?php

declare(strict_types=1);

use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Core\Models\Page;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Tests\Fixtures\SiteScopedMediaUser;
use Capell\MediaLibrary\Tests\Fixtures\TestCuratorOwner;
use Capell\Tests\Fixtures\ShortRecordForm;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

it('refuses a picture that only another site uses in the short form too', function (): void {
    $owner = TestCuratorOwner::query()->create(['name' => 'Uploader']);
    [$offered, $elsewhere] = array_map(static fn (string $name) => $owner->addMediaFromUploadedFile(UploadedFile::fake()->image($name), 'image'), ['offered.jpg', 'elsewhere.jpg']);
    throw_unless($offered instanceof CuratorMedia && $elsewhere instanceof CuratorMedia, RuntimeException::class);
    Page::factory()->create(['meta' => ['image_id' => $elsewhere->getKey()]]);
    $page = Page::factory()->withTranslations()->create(['meta' => ['kept' => 'yes']]);
    Relation::morphMap(['media-picker-user' => SiteScopedMediaUser::class]);
    $this->actingAs(new SiteScopedMediaUser([$page->site_id]));

    $form = Livewire::test(ShortRecordForm::class, ['record' => $page, 'configurator' => LandingPageConfigurator::class]);
    $form->set('data.meta.image_id', [$elsewhere->refresh()->toArray()])->call('save')->assertHasErrors('data.meta.image_id');
    expect(data_get($page->refresh()->meta, 'image_id'))->toBeNull();

    $form->set('data.meta.image_id', [$offered->refresh()->toArray()])->call('save')->assertHasNoErrors();
    expect($page->refresh()->meta)->toMatchArray(['image_id' => $offered->getKey(), 'kept' => 'yes']);
});
