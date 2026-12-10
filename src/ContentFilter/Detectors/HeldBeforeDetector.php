<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\ContentFilter\Detectors;

use Flarum\User\User;
use FoF\AntiSpam\ContentFilter\AbstractDetector;
use FoF\AntiSpam\ContentFilter\SpamScore;
use FoF\AntiSpam\Model\PostCheck;
use Illuminate\Database\Eloquent\Builder;

/**
 * A spammer whose post is held rewrites it until a version gets through, so a new account's
 * posts are held while one is.
 */
class HeldBeforeDetector extends AbstractDetector
{
    public function analyze(string $content, User $user, array $context = []): SpamScore
    {
        if (($context['type'] ?? null) !== 'post' || ! empty($context['post_id']) || ! $user->exists) {
            return new SpamScore();
        }

        if (! $this->config->get('hold_after_catch') || ! $this->isNewAccount($user)) {
            return new SpamScore();
        }

        if (! $this->heldBefore($user)) {
            return new SpamScore();
        }

        return new SpamScore(
            // At a threshold of 0 a zero score would be dropped, and the post published.
            score: max(1, (int) $this->config->get('spam_threshold')),
            reasons: ['An earlier post from this account was held as spam'],
            metadata: ['detector' => 'held_before']
        );
    }

    /**
     * Whether the account's latest decisive catch holds it; one a moderator overturned releases it.
     *
     * The model's verdicts count only once a moderator decides: a discussion title can talk the
     * model into calling a reply spam. A flag on a published post counts only once confirmed, so
     * dismissing one doesn't release a post still held.
     */
    protected function heldBefore(User $user): bool
    {
        $latest = PostCheck::query()
            ->where('user_id', $user->id)
            ->where('held', false)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->where('caught_by', PostCheck::CAUGHT_BY_RULES)
                    ->where('rules_score', '>=', (int) $this->config->get('spam_threshold')))
                ->orWhere('caught_by', PostCheck::CAUGHT_BY_FOLLOW_UP)
                ->orWhere(fn (Builder $query) => $query
                    ->whereIn('caught_by', [PostCheck::CAUGHT_BY_RULES, PostCheck::CAUGHT_BY_AI])
                    ->where('outcome', PostCheck::OUTCOME_CONFIRMED))
                ->orWhere(fn (Builder $query) => $query
                    ->where('caught_by', PostCheck::CAUGHT_BY_AI)
                    ->where('outcome', PostCheck::OUTCOME_OVERTURNED)))
            ->orderByDesc('caught_at')
            ->orderByDesc('id')
            ->toBase()
            ->first(['outcome']);

        return $latest !== null && $latest->outcome !== PostCheck::OUTCOME_OVERTURNED;
    }

    public function getName(): string
    {
        return 'Earlier Catch Detector';
    }

    public function getDescription(): string
    {
        return "Holds a new account's posts while one of its posts is held as spam, until a moderator approves it";
    }
}
