<?php

namespace Jovian\Media\AVKit\Providers;

use Surface\Media\MediaPlayerManager;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\Media\AVKit\Media\AVKitPlayer;

class AVKitServiceProvider extends ServiceProvider
{
    /**
     * Adds this library's player to topside's manager, for config.media.player to name.
     */
    public function register(): void
    {
        $this->callAfterResolving(
            MediaPlayerManager::class,
            fn(MediaPlayerManager $players) => $players->extend('avkit', fn() => new AVKitPlayer()),
        );
    }
}
