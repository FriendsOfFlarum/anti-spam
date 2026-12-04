<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Listener;

use Flarum\Discussion\Event\Renamed;
use Flarum\Discussion\Event\Started;
use Flarum\Flags\Flag;
use FoF\AntiSpam\Ai\PostJudgement;
use FoF\AntiSpam\ContentFilter\Detectors\AiDetector;
use FoF\AntiSpam\Model\PostCheck;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Checks discussion titles for spam when created and when renamed.
 */
class CheckDiscussionContent extends AbstractContentCheck
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Started::class, [$this, 'checkDiscussion']);
        // Authors may rename their own discussions for a while after starting them, which would
        // otherwise let a clean title be swapped for the payload once it is through.
        $events->listen(Renamed::class, [$this, 'checkDiscussion']);
    }

    public function checkDiscussion(Started|Renamed $event): void
    {
        $discussion = $event->discussion;
        $actor = $event->actor;

        if ($actor === null) {
            return;
        }

        // Don't check if actor is staff
        if ($this->isStaff($actor)) {
            return;
        }

        $title = $discussion->title ?? '';

        if ($this->shouldSkipAnalysis($title)) {
            return;
        }

        // Analyze title
        $result = $this->analyzer->analyze($title, $actor, [
            'type' => 'discussion_title',
            'discussion_id' => $discussion->id,
            // The opening post's call, if one was made, showed the model the title.
            'ignore_detectors' => $event instanceof Started ? [AiDetector::class] : [],
        ]);

        // No spam indicators detected at all
        if (! $this->shouldProcessResult($result)) {
            return;
        }

        // Log spam detection
        $this->logSpamDetection($actor, $result, 'discussion title', ['title' => $title]);

        // Take actions if above threshold
        if ($result->shouldUnapprove()) {
            $this->unapprove($discussion);

            // The title holds it now: a clean verdict on the opening post must not publish it.
            if ($discussion->first_post_id) {
                PostCheck::query()->where('post_id', $discussion->first_post_id)->update(['held' => false]);
                Flag::query()->where('post_id', $discussion->first_post_id)->where('type', PostJudgement::FLAG_TYPE)->delete();
            }
        }

        if ($result->shouldFlag() && $discussion->first_post_id) {
            $this->flagFirstPost($discussion, $result);
        }

        if (($result->shouldFlag() || $result->shouldUnapprove()) && $discussion->first_post_id) {
            $this->recordCatch($discussion->first_post_id, $discussion->id, $result);
        }
    }

    /**
     * Create a moderation flag on first post.
     */
    private function flagFirstPost(\Flarum\Discussion\Discussion $discussion, \FoF\AntiSpam\ContentFilter\AnalysisResult $result): void
    {
        if ($this->isAlreadyFlaggedForSpam($discussion->first_post_id)) {
            return;
        }

        $this->createSpamFlag($discussion->firstPost, $result, 'in discussion title');
    }
}
