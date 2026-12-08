<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Access;

use Flarum\Extension\ExtensionManager;
use Flarum\User\User;

/**
 * Whether an actor may delete discussions or posts anywhere at all, before there is a discussion
 * to ask about. Whether they may delete a particular one is still for its policy to say: with
 * flarum/tags, a permission can be given in some tags and not others.
 */
class DeletePermissions
{
    public function __construct(protected ExtensionManager $extensions)
    {
    }

    public function discussions(User $actor): bool
    {
        return $this->anywhere($actor, 'discussion.delete');
    }

    public function posts(User $actor): bool
    {
        return $this->anywhere($actor, 'discussion.deletePosts');
    }

    protected function anywhere(User $actor, string $permission): bool
    {
        if ($actor->hasPermission($permission)) {
            return true;
        }

        // Tag permissions outlive flarum/tags being disabled, and then grant nothing.
        return $this->extensions->isEnabled('flarum-tags') && $actor->hasPermissionLike('.'.$permission);
    }
}
