<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->table('blocked_registrations', function (Blueprint $table) {
            $table->index('attempted_at');
        });
    },

    'down' => function (Builder $schema) {
        $schema->table('blocked_registrations', function (Blueprint $table) {
            $table->dropIndex(['attempted_at']);
        });
    },
];
