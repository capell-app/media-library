<?php

declare(strict_types=1);

use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\MediaLibrary\Actions\CopyMediaPictureAction;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\CuratorMediaSiteAccess;
use Capell\MediaLibrary\Tests\Fixtures\SiteScopedMediaUser;
use Capell\MediaLibrary\Tests\Fixtures\WindowPicture;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    config()->set('filesystems.disks.public.visibility', 'public');
    $this->site = Site::factory()->createOne();
    $this->otherSite = Site::factory()->createOne();
    $this->editor = new SiteScopedMediaUser([$this->site->id]);
    $this->otherEditor = new SiteScopedMediaUser([$this->otherSite->id]);
    $this->both = new SiteScopedMediaUser([$this->site->id, $this->otherSite->id]);
});

it('after the picture moved to another site and was deleted, the old site does not get the copy back', function (): void {
    $this->actingAs($this->both);
    $page = Page::factory()->createOne(['site_id' => $this->site->id]);
    $picture = WindowPicture::of($page, 'Harbour');
    $copy = CopyMediaPictureAction::run($picture, 'public', null, 'public');
    Page::query()->whereKey($page->id)->update(['site_id' => $this->otherSite->id]);
    $picture = Media::query()->findOrFail($picture->id);

    expect(CuratorMediaSiteAccess::canUse($this->editor, $copy))->toBeFalse()
        ->and(CuratorMediaSiteAccess::canUse($this->otherEditor, $copy))->toBeTrue();

    $this->actingAs($this->otherEditor);
    expect(CopyMediaPictureAction::run($picture, 'public', null, 'public')->id)->toBe($copy->id);
    $picture->forceDelete();
    $copy = CuratorMedia::query()->findOrFail($copy->id);

    expect([CuratorMediaSiteAccess::canUse($this->editor, $copy), CuratorMediaSiteAccess::canUse($this->otherEditor, $copy)])->toBe([false, true]);
});

it('also when the page itself is deleted for good, straight away or from the bin', function (bool $bin): void {
    $this->actingAs($this->both);
    $page = Page::factory()->createOne(['site_id' => $this->site->id]);
    $picture = WindowPicture::of($page, 'Harbour');
    $copy = CopyMediaPictureAction::run($picture, 'public', null, 'public');
    Page::query()->whereKey($page->id)->update(['site_id' => $this->otherSite->id]);
    $page = Page::query()->whereKey($page->id)->sole();

    if ($bin) {
        $page->delete();
    }

    $page->forceDelete();
    Media::query()->withTrashed()->whereKey($picture->id)->get()->each->forceDelete();
    $copy = CuratorMedia::query()->findOrFail($copy->id);
    expect([CuratorMediaSiteAccess::canUse($this->editor, $copy), CuratorMediaSiteAccess::canUse($this->otherEditor, $copy)])->toBe([false, true]);
})->with([false, true]);

it('lets the other site duplicate its own page that shows a copy in its text', function (string $kind): void {
    $this->actingAs($this->both);
    $picture = WindowPicture::of($this->site, 'Harbour');
    $copy = $kind === 'copy' ? CopyMediaPictureAction::run($picture, 'public', null, 'public')
        : CuratorMedia::query()->create(['disk' => 'public', 'visibility' => 'public', 'name' => 'up', 'path' => 'up.jpg', 'size' => 1, 'type' => 'image/jpeg', 'ext' => 'jpg']);
    $page = Page::factory()->createOne(['site_id' => $this->otherSite->id, 'meta' => ['image_id' => $copy->id]]);
    Translation::factory()->language($this->otherSite->language)->translatable($page)->createOne([
        'title' => 'T', 'meta' => ['slug' => 't', 'image_id' => $copy->id],
        'content' => json_encode([['type' => 'image', 'data' => ['image_id' => $copy->id, 'media_id' => $copy->id]]]),
    ]);

    $this->actingAs($this->otherEditor);
    $page = $page->fresh();
    $defaults = resolve(ReplicatePageAction::class)->getDefaults($page);
    expect(ReplicatePageAction::run($page, $defaults)->id)->not->toBe($page->id);
})->with(['upload', 'copy']);

it('still refuses a number of another site that no page here shows', function (): void {
    $this->actingAs($this->editor);
    $copy = CopyMediaPictureAction::run(WindowPicture::of($this->site, 'Harbour'), 'public', null, 'public');
    $page = Page::factory()->createOne(['site_id' => $this->otherSite->id]);
    $this->actingAs($this->otherEditor);

    expect(fn (): bool => $page->update(['meta' => ['image_id' => $copy->id]]))->toThrow(ValidationException::class);
});
