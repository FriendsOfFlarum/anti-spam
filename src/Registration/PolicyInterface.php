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

/**
 * Decide whether to accept a sign-up after the honeypot and any StopForumSpam lookup.
 */
interface PolicyInterface
{
    /**
     * Return Decision::defer() to leave the decision to other policies and FoF,
     * Decision::allow() to override the StopForumSpam checks, or Decision::block()
     * to refuse the attempt. The first block wins over any allow.
     * Uncaught exceptions abort registration and propagate to Flarum.
     */
    public function decide(RegistrationAttempt $attempt): Decision;
}
