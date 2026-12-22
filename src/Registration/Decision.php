<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Registration;

final readonly class Decision
{
    private function __construct(
        public bool $allows = false,
        public bool $blocks = false
    ) {
    }

    public static function defer(): self
    {
        return new self();
    }

    public static function allow(): self
    {
        return new self(allows: true);
    }

    public static function block(): self
    {
        return new self(blocks: true);
    }
}
