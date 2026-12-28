<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support;

/**
 * The secret that signs the addresses of the library's small pictures. Curator answers with an error without one, so
 * the picker broke as soon as a site held a photo. A site that has none gets one from its application key: the same on
 * every request and server, and the key cannot be read from it.
 */
final class PictureToken
{
    private const string CONTEXT = 'capell-media-library.picture-token';

    public static function ensure(): void
    {
        if (blank(config('curator.glide_token'))) {
            config()->set('curator.glide_token', self::derived());
        }
    }

    public static function isChosen(): bool
    {
        $token = config('curator.glide_token');

        return filled($token) && $token !== self::derived();
    }

    /** Null without an application key: a token that anybody can work out would sign nothing. */
    private static function derived(): ?string
    {
        $key = config('app.key');

        return is_string($key) && $key !== '' ? hash_hmac('sha256', self::CONTEXT, $key) : null;
    }
}
