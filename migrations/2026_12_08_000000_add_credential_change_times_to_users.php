<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

use Flarum\Database\Migration;

return Migration::addColumns('users', [
    'email_changed_at' => ['dateTime', 'nullable' => true],
    'password_changed_at' => ['dateTime', 'nullable' => true],
]);
