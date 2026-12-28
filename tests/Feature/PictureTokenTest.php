<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\MediaLibrary\Actions\InstallMediaLibraryPackageAction;
use Capell\MediaLibrary\MediaLibraryServiceProvider;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Tests\Fixtures\TestCuratorOwner;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/** Starts the package again, as the next request of a site with this token does. */
function bootMediaLibraryWithToken(?string $token): void
{
    config()->set('curator.glide_token', $token);
    $provider = app()->getProvider(MediaLibraryServiceProvider::class);
    throw_unless($provider instanceof MediaLibraryServiceProvider, RuntimeException::class);

    // The runtime of a package starts once in an application, so it is started here by hand.
    Closure::bind(fn () => $provider->bootInstalledRuntime(), null, MediaLibraryServiceProvider::class)();
}

function installMediaLibraryWithEnvironment(string $contents): string
{
    $directory = sys_get_temp_dir() . '/media-library-' . bin2hex(random_bytes(6));
    mkdir($directory);
    file_put_contents($directory . '/.env', $contents);
    app()->useEnvironmentPath($directory);

    try {
        InstallMediaLibraryPackageAction::run(CapellCore::getPackage(MediaLibraryServiceProvider::$packageName));

        return (string) file_get_contents($directory . '/.env');
    } finally {
        unlink($directory . '/.env');
        rmdir($directory);
    }
}

it('shows the photos in the picker of a site without a picture token', function (?string $token): void {
    // Bug caught: the picker answered with an error as soon as the library held a photo.
    bootMediaLibraryWithToken($token);

    $media = TestCuratorOwner::query()->create(['name' => 'Uploader'])
        ->addMediaFromUploadedFile(UploadedFile::fake()->image('shared-hero.jpg'), 'image');
    throw_unless($media instanceof CuratorMedia, RuntimeException::class);

    Livewire::test('curator-panel', ['settings' => []])->set('search', 'shared')->assertSee('shared-hero');
    $address = $media->thumbnail_url;

    // The next request signs the same address, or the picture would not load.
    bootMediaLibraryWithToken($token);
    expect($media->fresh()?->thumbnail_url)->toBe($address)
        ->and(config('curator.glide_token'))->not->toContain(config()->string('app.key'));
})->with([null, '']);

it('leaves the picture token that a site has chosen', function (): void {
    bootMediaLibraryWithToken('chosen');

    expect(config('curator.glide_token'))->toBe('chosen')
        ->and(installMediaLibraryWithEnvironment("APP_NAME=Capell\nCURATOR_GLIDE_TOKEN=chosen\n"))
        ->toBe("APP_NAME=Capell\nCURATOR_GLIDE_TOKEN=chosen\n");
});

it('leaves a token that the environment file holds and the running process has not read yet', function (): void {
    // Bug caught: a worker that started before the token was written replaced it, and every picture got a new address.
    bootMediaLibraryWithToken(null);

    expect(installMediaLibraryWithEnvironment("APP_NAME=Capell\nCURATOR_GLIDE_TOKEN=chosen\n"))
        ->toBe("APP_NAME=Capell\nCURATOR_GLIDE_TOKEN=chosen\n")
        ->and(config('curator.glide_token'))->toBe('chosen');
});

it('writes no first token once the library holds a picture', function (): void {
    // Bug caught: a site that ran on the token made from its key got a written one, and every picture address changed.
    bootMediaLibraryWithToken(null);

    $media = TestCuratorOwner::query()->create(['name' => 'Uploader'])
        ->addMediaFromUploadedFile(UploadedFile::fake()->image('hero.jpg'), 'image');
    throw_unless($media instanceof CuratorMedia, RuntimeException::class);
    $address = $media->thumbnail_url;

    expect(installMediaLibraryWithEnvironment("APP_NAME=Capell\n"))->toBe("APP_NAME=Capell\n")
        ->and($media->fresh()?->thumbnail_url)->toBe($address);
});

it('gives a new site a picture token of its own, and uses it at once', function (string $environment): void {
    bootMediaLibraryWithToken(null);

    $stored = installMediaLibraryWithEnvironment($environment);

    expect($stored)->toContain('APP_NAME=Capell')
        ->and(preg_match('/^CURATOR_GLIDE_TOKEN=(\S{32,})\s*$/m', $stored, $found))->toBe(1)
        ->and(config('curator.glide_token'))->toBe($found[1] ?? null);
})->with(["APP_NAME=Capell\n", "APP_NAME=Capell\nCURATOR_GLIDE_TOKEN=\n"]);

it('installs where the environment file cannot be written', function (): void {
    bootMediaLibraryWithToken(null);
    app()->useEnvironmentPath(sys_get_temp_dir() . '/no-such-folder-' . bin2hex(random_bytes(6)));

    InstallMediaLibraryPackageAction::run(CapellCore::getPackage(MediaLibraryServiceProvider::$packageName));

    expect(config('curator.glide_token'))->not->toBeEmpty();
});
