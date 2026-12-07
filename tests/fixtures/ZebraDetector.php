<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Tests\fixtures;

use Flarum\User\User;
use FoF\AntiSpam\ContentFilter\AbstractDetector;
use FoF\AntiSpam\ContentFilter\SpamScore;

class ZebraDetector extends AbstractDetector
{
    public function analyze(string $content, User $user, array $context = []): SpamScore
    {
        return $this->shouldMonitorUser($user) && str_contains($content, 'zebra')
            ? new SpamScore(60, ['Mentions a zebra'])
            : new SpamScore();
    }

    public function getName(): string
    {
        return 'Zebra Detector';
    }

    public function getDescription(): string
    {
        return 'Detects zebras';
    }
}
