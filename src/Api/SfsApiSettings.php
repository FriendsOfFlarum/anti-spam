<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Api;

use Flarum\Settings\OverrideSettingsRepository;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\AntiSpam\SfsMode;
use Illuminate\Container\Attributes\Give;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * Resolve immediately before a lookup or report. A worker or read replica may
 * still have online settings after an administrator has switched to offline.
 */
class SfsApiSettings extends OverrideSettingsRepository
{
    public function __construct(
        SettingsRepositoryInterface $settings,
        ConnectionInterface $database,
        #[Give('flarum.settings.default')] Collection $defaults
    ) {
        $keys = [SfsMode::SETTING, 'fof-anti-spam.sfs-lookup', SfsClient::KEY];
        $saved = $database->table('settings')->useWritePdo()->whereIn('key', $keys)->pluck('value', 'key');

        parent::__construct($settings, $saved->all() + $defaults->only($keys)->all());
    }
}
