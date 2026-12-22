<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use FoF\AntiSpam\Registration\PolicyInterface;
use Illuminate\Contracts\Container\Container;

class RegistrationPolicy implements ExtenderInterface
{
    /** @param class-string<PolicyInterface> $policy Resolved when a visitor tries to register. */
    public function __construct(private readonly string $policy)
    {
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->tag($this->policy, PolicyInterface::class);
    }
}
