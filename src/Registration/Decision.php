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

use Illuminate\Support\Str;

final readonly class Decision
{
    private function __construct(
        public bool $allows = false,
        public bool $blocks = false,
        public ?string $explanation = null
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

    /**
     * The optional explanation appears only in the admin log. Keep it free of personal data.
     */
    public static function block(?string $explanation = null): self
    {
        $explanation = Str::squish(mb_scrub($explanation ?? '', 'UTF-8'));

        return new self(blocks: true, explanation: $explanation === '' ? null : mb_substr($explanation, 0, 300));
    }
}
