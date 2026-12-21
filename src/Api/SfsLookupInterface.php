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

/**
 * Looks up registration details using the StopForumSpam API or downloaded blocklists.
 * The caller decides whether to block the registration or submit a spam report.
 */
interface SfsLookupInterface
{
    /**
     * Check the IP address, email address and username for known spam activity.
     * Skip any argument that is null.
     *
     * Return an SfsResponse identifying which values matched. A lookup with no
     * matches still succeeds. Return an unsuccessful response if the source is unavailable.
     */
    public function check(?string $ip, ?string $email, ?string $username): SfsResponse;
}
