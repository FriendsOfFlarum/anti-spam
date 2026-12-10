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

use Carbon\Carbon;
use Flarum\Approval\Event\PostWasApproved;
use Flarum\Discussion\Event\Deleted as DiscussionDeleted;
use Flarum\Discussion\Event\Hidden as DiscussionHidden;
use Flarum\Flags\Event\Created as FlagCreated;
use Flarum\Flags\Event\Deleting as FlagDismissed;
use Flarum\Flags\Flag;
use Flarum\Post\Event\Deleted as PostDeleted;
use Flarum\Post\Event\Hidden as PostHidden;
use Flarum\Post\Post;
use Flarum\User\Event\Deleted as UserDeleted;
use Flarum\User\User;
use FoF\AntiSpam\Ai\PostJudgement;
use FoF\AntiSpam\Model\PostCheck;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;

/**
 * What moderators made of each caught post, for the dashboard. The first decision counts, except
 * that removing a post in the request that dismissed its flags confirms it: the flag bar
 * dismisses them before hiding.
 */
class RecordModerationOutcomes
{
    /**
     * While a spammer's content is removed in bulk, which records it with confirm() instead.
     */
    public static bool $paused = false;

    /**
     * @var array<int, true>
     */
    private array $dismissedNow = [];

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(FlagCreated::class, [$this, 'flagged']);
        $events->listen(FlagDismissed::class, [$this, 'dismissed']);
        $events->listen(PostWasApproved::class, [$this, 'approved']);
        $events->listen(PostHidden::class, [$this, 'postRemoved']);
        $events->listen(PostDeleted::class, [$this, 'postRemoved']);
        $events->listen(DiscussionHidden::class, [$this, 'discussionRemoved']);
        $events->listen(DiscussionDeleted::class, [$this, 'discussionRemoved']);
        $events->listen(UserDeleted::class, [$this, 'userDeleted']);
    }

    public function flagged(FlagCreated $event): void
    {
        $flag = $event->flag;

        if ($flag->type !== 'user' || $flag->reason !== 'spam' || $flag->post === null) {
            return;
        }

        // Two members may flag it at once.
        PostCheck::query()->insertOrIgnore([
            'post_id' => $flag->post->id,
            'discussion_id' => $flag->post->discussion_id,
            'user_id' => $flag->post->user_id,
            'created_at' => Carbon::now(),
        ]);
        PostCheck::query()->where('post_id', $flag->post->id)->whereNull('caught_by')->update([
            'caught_by' => PostCheck::CAUGHT_BY_MEMBERS,
            'caught_at' => Carbon::now(),
        ]);
    }

    public function dismissed(FlagDismissed $event): void
    {
        if ($event->flag->type === PostJudgement::FLAG_TYPE) {
            return;
        }

        $this->dismissedNow[$event->flag->post_id] = true;
        $this->decide(PostCheck::query()->where('post_id', $event->flag->post_id), PostCheck::OUTCOME_OVERTURNED);
    }

    public function approved(PostWasApproved $event): void
    {
        if (isset(PostJudgement::$releasing[$event->post->id])) {
            return;
        }

        $this->stopWaiting($event->post->id);
        $this->decide(PostCheck::query()->where('post_id', $event->post->id), PostCheck::OUTCOME_OVERTURNED);
    }

    public function postRemoved(PostHidden|PostDeleted $event): void
    {
        if (self::$paused) {
            return;
        }

        // An author may restore what they hid, which leaves it waiting.
        if (! $this->byModerator($event->actor, $event->post->user_id)) {
            return;
        }

        $this->stopWaiting($event->post->id);
        $this->decide(PostCheck::query()->where('post_id', $event->post->id), PostCheck::OUTCOME_CONFIRMED, isset($this->dismissedNow[$event->post->id]));
    }

    public function discussionRemoved(DiscussionHidden|DiscussionDeleted $event): void
    {
        if (self::$paused) {
            return;
        }

        if (! $this->byModerator($event->actor, $event->discussion->user_id)) {
            return;
        }

        $posts = Post::query()->where('discussion_id', $event->discussion->id)->select('id');

        Flag::query()->whereIn('post_id', $posts)->where('type', PostJudgement::FLAG_TYPE)->delete();
        PostCheck::query()->where('discussion_id', $event->discussion->id)->where('held', true)->update(['held' => false, 'moderated' => true]);
        // By the checks' own author, not the posts': a deleted discussion's posts are gone already.
        // Other members' replies say nothing about whether the discussion was spam.
        $this->decide(
            PostCheck::query()->where('discussion_id', $event->discussion->id)->where('user_id', $event->discussion->user_id),
            PostCheck::OUTCOME_CONFIRMED
        );
    }

    /**
     * Without a foreign key the ID would stay, and some databases give it to the next sign-up.
     */
    public function userDeleted(UserDeleted $event): void
    {
        PostCheck::query()->where('user_id', $event->user->id)->update(['user_id' => null]);
    }

    /**
     * Confirms the catches among a spammer's posts and discussions, and stops any of their posts
     * waiting for a verdict.
     */
    public static function confirm(User $user): void
    {
        $posts = $user->posts()->select('id');

        Flag::query()->whereIn('post_id', $posts)->where('type', PostJudgement::FLAG_TYPE)->delete();
        PostCheck::query()->whereIn('post_id', $posts)->update(['held' => false, 'moderated' => true]);

        (new static())->decide(
            PostCheck::query()->where(fn (Builder $q) => $q->whereIn('post_id', $posts)->orWhereIn('discussion_id', $user->discussions()->select('id'))),
            PostCheck::OUTCOME_CONFIRMED
        );
    }

    /**
     * A moderator has dealt with the post, so the verdict mustn't undo it.
     */
    protected function stopWaiting(int $postId): void
    {
        Flag::query()->where('post_id', $postId)->where('type', PostJudgement::FLAG_TYPE)->delete();
        PostCheck::query()->where('post_id', $postId)->update(['held' => false, 'moderated' => true]);
    }

    /**
     * Authors removing their own posts say nothing about whether they were spam.
     */
    protected function byModerator(?User $actor, ?int $authorId): bool
    {
        return $actor !== null && $actor->id !== $authorId;
    }

    /**
     * @param Builder<PostCheck> $checks
     */
    protected function decide(Builder $checks, string $outcome, bool $overrideDismissal = false): void
    {
        $checks->whereNotNull('caught_by')
            ->where(fn (Builder $q) => $overrideDismissal
                ? $q->whereNull('outcome')->orWhere('outcome', PostCheck::OUTCOME_OVERTURNED)
                : $q->whereNull('outcome'))
            ->update([
                'outcome' => $outcome,
                'decided_at' => Carbon::now(),
            ]);
    }
}
