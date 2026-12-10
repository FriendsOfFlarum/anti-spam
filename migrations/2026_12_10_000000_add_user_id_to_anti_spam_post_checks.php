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

/**
 * The author, kept with the catch, so deleting the post doesn't erase what the account did.
 */
return [
    'up' => function (Builder $schema) {
        $schema->table('anti_spam_post_checks', function (Blueprint $table) {
            $table->unsignedInteger('user_id')->nullable()->index();
        });

        $db = $schema->getConnection();
        $grammar = $db->getQueryGrammar();

        // A correlated subquery, as update joins differ between drivers.
        $db->table('anti_spam_post_checks')->update([
            'user_id' => $db->raw('(select '.$grammar->wrap('posts.user_id').' from '.$grammar->wrapTable('posts')
                .' where '.$grammar->wrap('posts.id').' = '.$grammar->wrap('anti_spam_post_checks.post_id').')'),
        ]);
    },

    'down' => function (Builder $schema) {
        $schema->table('anti_spam_post_checks', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
    },
];
