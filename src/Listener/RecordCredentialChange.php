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
use Flarum\User\Event\PasswordChanged;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * An email or password change can restart the monitoring window. See MonitoredUsers.
 */
class RecordCredentialChange
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(EmailChanged::class, fn (EmailChanged $event) => $this->record($event->user, 'email_changed_at'));
        // Recorded whether or not the setting is on, so turning it on covers changes made before.
        $events->listen(PasswordChanged::class, fn (PasswordChanged $event) => $this->record($event->user, 'password_changed_at'));
    }

    protected function record(User $user, string $column): void
    {
        $now = Carbon::now();

        // The user is already saved: a query, so the model is not left dirty for whoever saves it next.
        $user->newQuery()->whereKey($user->getKey())->update([$column => $now]);
        $user->setAttribute($column, $now);
        $user->syncOriginalAttribute($column);
    }
}
