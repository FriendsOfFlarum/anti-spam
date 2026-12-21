<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Providers;

use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\AntiSpam\Api\SfsClient;
use FoF\AntiSpam\Api\SfsLookupInterface;
use FoF\AntiSpam\Blocklist\LocalSfsLookup;
use FoF\AntiSpam\SfsMode;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;

class SfsProvider extends AbstractServiceProvider
{
    public function register()
    {
        $this->container->bind(SfsLookupInterface::class, function (Container $container) {
            $mode = SfsMode::current($container->make(SettingsRepositoryInterface::class));

            return $container->make($mode === SfsMode::Online ? SfsClient::class : LocalSfsLookup::class);
        });

        $this->container->singleton(SfsClient::class, function (Container $container) {
            return new SfsClient(
                $container->make(SettingsRepositoryInterface::class),
                $container->make(Store::class),
                $container->make(LoggerInterface::class)
            );
        });
    }
}
