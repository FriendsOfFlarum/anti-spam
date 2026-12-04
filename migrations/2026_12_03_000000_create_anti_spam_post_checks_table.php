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
use Illuminate\Database\Schema\Blueprint;

/**
 * What caught each post the content filter or its members caught, and what moderators made of
 * it. No foreign keys: a row outlives the post, so a deleted spam post still counts.
 */
return Migration::createTable(
    'anti_spam_post_checks',
    function (Blueprint $table) {
        $table->increments('id');
        $table->unsignedInteger('post_id')->unique();
        $table->unsignedInteger('discussion_id')->index();
        $table->unsignedTinyInteger('rules_score')->default(0);
        $table->string('ai_verdict', 16)->nullable();
        $table->unsignedTinyInteger('ai_confidence')->nullable();
        $table->timestamp('judged_at')->nullable()->index();
        $table->boolean('held')->default(false)->index();
        $table->boolean('moderated')->default(false);
        $table->string('caught_by', 16)->nullable();
        $table->timestamp('caught_at')->nullable()->index();
        $table->string('outcome', 16)->nullable();
        $table->timestamp('decided_at')->nullable();
        $table->timestamp('created_at')->index();
    }
);
