<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Job;

use Flarum\Queue\AbstractJob;
use FoF\AntiSpam\Ai\PostJudgement;

/**
 * After the commit, so a new discussion's opening post isn't judged inside the transaction that
 * creates it. On the sync queue it still runs within the request, which then waits for the model.
 */
class JudgePost extends AbstractJob
{
    public function __construct(
        public int $postId,
        public int $rulesScore,
        public bool $isNew,
        public string $contentHash,
        public ?int $actorId = null
    ) {
        $this->afterCommit();
    }

    public function handle(PostJudgement $judgement): void
    {
        $judgement->judge($this->postId, $this->rulesScore, $this->isNew, $this->contentHash, $this->actorId);
    }
}
