<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Listener;

use Carbon\Carbon;
use Flarum\User\Event\EmailChanged;

/**
 * An email change restarts the monitoring window. See MonitoredUsers.
 */
class RecordEmailChange
{
    public function handle(EmailChanged $event): void
    {
        $user = $event->user;
        $now = Carbon::now();

        // The user is already saved: a query, so the model is not left dirty for whoever saves it next.
        $user->newQuery()->whereKey($user->getKey())->update(['email_changed_at' => $now]);
        $user->email_changed_at = $now;
        $user->syncOriginalAttribute('email_changed_at');
    }
}
