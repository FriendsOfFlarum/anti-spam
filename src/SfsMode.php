<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam;

use Flarum\Settings\SettingsRepositoryInterface;
use FoF\AntiSpam\Api\SfsClient;

enum SfsMode: string
{
    case Online = 'online';
    case Offline = 'offline';
    case Disabled = 'disabled';

    public const SETTING = 'fof-anti-spam.sfsMode';

    /** Treat unknown modes as disabled so an invalid setting cannot send user data to the API. */
    public static function current(SettingsRepositoryInterface $settings): self
    {
        return self::tryFrom((string) $settings->get(self::SETTING)) ?? self::Disabled;
    }

    public static function canReport(SettingsRepositoryInterface $settings): bool
    {
        return self::current($settings) === self::Online && ! empty($settings->get(SfsClient::KEY));
    }
}
