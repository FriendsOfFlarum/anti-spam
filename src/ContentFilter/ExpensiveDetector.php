<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\ContentFilter;

/**
 * A detector that costs something to run, such as a call to an outside service. It runs after
 * the ordinary detectors, so the score they gave is in its context as `score_so_far`, and it can
 * skip itself when it couldn't change the outcome.
 */
interface ExpensiveDetector extends DetectorInterface
{
}
