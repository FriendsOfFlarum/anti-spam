<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Ai;

use Carbon\Carbon;
use Flarum\Approval\Event\PostWasApproved;
use Flarum\Extension\ExtensionManager;
use Flarum\Flags\Event\Cleared;
use Flarum\Flags\Flag;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\User\User;
use FoF\AntiSpam\ContentFilter\Analyzer;
use FoF\AntiSpam\ContentFilter\ConfigurationManager;
use FoF\AntiSpam\ContentFilter\Detectors\AiDetector;
use FoF\AntiSpam\ContentFilter\FlagAccount;
use FoF\AntiSpam\Event\PostWasFlaggedAsSpam;
use FoF\AntiSpam\Model\PostCheck;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Log\LoggerInterface;
use Throwable;

class PostJudgement
{
    public const string FLAG_TYPE = 'ai_check';

    /**
     * Long enough for a busy queue, short enough that a genuine newcomer isn't left wondering.
     */
    public const int HOLD_MINUTES = 10;

    /**
     * Flags this extension's own checks raise. Any other on a held post means something else
     * wants it held, so it is left for a moderator.
     */
    private const array OWN_FLAG_TYPES = [self::FLAG_TYPE, 'spam'];

    /**
     * Posts this class is approving, so the approval isn't taken for a moderator's.
     *
     * @var array<int, true>
     */
    public static array $releasing = [];

    public function __construct(
        protected Analyzer $analyzer,
        protected ConfigurationManager $config,
        protected FlagAccount $flagAccount,
        protected Dispatcher $events,
        protected LoggerInterface $log,
        protected ExtensionManager $extensions
    ) {
    }

    public function detector(): ?AiDetector
    {
        foreach ($this->analyzer->getDetectors() as $detector) {
            if ($detector instanceof AiDetector) {
                return $detector;
            }
        }

        return null;
    }

    public static function contentHash(Post $post): string
    {
        return hash('sha256', (string) ($post->getAttributes()['content'] ?? ''));
    }

    public function judge(int $postId, int $rulesScore, bool $isNew, string $contentHash, ?int $actorId = null): void
    {
        $post = Post::query()->find($postId);

        // Edited since: a later job judges the new text, or the sweep publishes it.
        if (! $post instanceof CommentPost || self::contentHash($post) !== $contentHash) {
            return;
        }

        $check = PostCheck::forPost($post->id, $post->discussion_id, $post->user_id);

        // Its author hid it while it waited. Restored, it is published by the sweep.
        if ($check->held && $post->hidden_at !== null) {
            return;
        }

        $detector = $this->detector();
        $account = $actorId === null || $actorId === $post->user_id ? $post->user : User::query()->find($actorId);
        $verdict = null;

        // A title the rules hold keeps the discussion for a moderator whatever the verdict.
        if ($detector !== null && $detector->isEnabled() && $account !== null && $post->hidden_at === null
            && $this->maySend($post, $check) && ! $this->titleHolds($post)) {
            try {
                $verdict = $detector->judge($post->content, $account, [
                    'type' => 'post',
                    'post_id' => $post->id,
                    'discussion_id' => $post->discussion_id,
                    'author_id' => $post->user_id,
                    'opening_post' => $post->number === 1,
                ]);
            } catch (Throwable $e) {
                $this->log->error("[FoF Anti Spam] The AI spam check failed: {$e->getMessage()}", ['exception' => $e]);
            }

            // The call takes seconds, in which the post may have been edited, or a moderator
            // may have acted on it.
            $judged = $post;
            $post = Post::query()->find($postId);

            if (! $post instanceof CommentPost || self::contentHash($post) !== $contentHash) {
                return;
            }

            if ($account->id === $post->user_id) {
                $post->setRelation('user', $account);
            }

            if ($judged->relationLoaded('discussion')) {
                $post->setRelation('discussion', $judged->discussion?->refresh());
            }

            $check->refresh();
        }

        $this->settle($post, $check, $rulesScore, $isNew, $verdict);
    }

    public function release(Post $post, PostCheck $check): void
    {
        $this->settle($post, $check, $check->rules_score, false, null);
    }

    /**
     * A private discussion is only sent when it is private because this extension holds its
     * opening post, not because flarum/approval or anything else holds it.
     */
    protected function maySend(Post $post, PostCheck $check): bool
    {
        if (! $post->discussion?->is_private) {
            return true;
        }

        return $check->held && $post->number === 1 && ! $this->heldByOthers($post);
    }

    protected function heldByOthers(Post $post): bool
    {
        return Flag::query()->where('post_id', $post->id)->whereNotIn('type', self::OWN_FLAG_TYPES)->exists();
    }

    /**
     * @param array{spam: bool, confidence: int, reason: string}|null $verdict
     */
    protected function settle(Post $post, PostCheck $check, int $rulesScore, bool $isNew, ?array $verdict): void
    {
        // All or nothing, so a retried job doesn't flag or publish the post twice.
        $cleared = $post->getConnection()->transaction(fn () => $this->apply($post, $check, $rulesScore, $isNew, $verdict));

        // Once the flags are final, so a moderator's live queue fetches what replaced it.
        if ($cleared) {
            $this->events->dispatch(new Cleared($post));
        }
    }

    /**
     * @param array{spam: bool, confidence: int, reason: string}|null $verdict
     * @return bool Whether the waiting flag was removed.
     */
    protected function apply(Post $post, PostCheck $check, int $rulesScore, bool $isNew, ?array $verdict): bool
    {
        $cleared = Flag::query()->where('post_id', $post->id)->where('type', self::FLAG_TYPE)->delete() > 0;

        // Dismissing the waiting flag decides nothing; approving, hiding or deleting the post does.
        $waiting = $check->held && ! $post->is_approved && $post->hidden_at === null;
        // A post people may have read, and replied to, is only ever flagged after the fact.
        $canHide = ! $check->moderated && ($isNew || $waiting);

        $spam = $verdict['spam'] ?? false;

        if ($verdict !== null) {
            $check->ai_verdict = $spam ? PostCheck::VERDICT_SPAM : PostCheck::VERDICT_CLEAN;
            $check->ai_confidence = $verdict['confidence'];
            $check->judged_at = Carbon::now();
        } elseif ($check->ai_verdict === PostCheck::VERDICT_PENDING) {
            $check->ai_verdict = PostCheck::VERDICT_UNANSWERED;
        }

        $total = min(100, $rulesScore + ($verdict === null ? 0 : (int) $this->detector()?->scoreFor($verdict, [
            'type' => 'post',
            'discussion_id' => $post->discussion_id,
            'author_id' => $post->user_id,
        ])));
        [$flag, $unapprove] = $this->actions($total);
        // Something else already holding the post leaves the verdict nothing to hide.
        $unapprove = $unapprove && $canHide && ($post->is_approved || $waiting);

        if ($spam && ($flag || $unapprove) && $this->actions($rulesScore) === [false, false]) {
            $check->markCaught(PostCheck::CAUGHT_BY_AI);
        }

        if ($spam && $flag) {
            /** @var array{spam: bool, confidence: int, reason: string} $verdict */
            $this->flag($post, $total, $verdict);
        }

        if ($unapprove) {
            if ($post->is_approved) {
                $this->unapprove($post);
            }

            // With spam flags off, as flarum/approval flags what it holds, so moderators see it.
            if (! Flag::query()->where('post_id', $post->id)->whereIn('type', ['spam', 'approval'])->exists()) {
                $this->approvalFlag($post);
            }
        } elseif ($waiting) {
            $this->approve($post);
        }

        $check->held = false;
        $check->save();

        return $cleared;
    }

    /**
     * @return array{0: bool, 1: bool} Whether to flag, and whether to hold.
     */
    protected function actions(int $score): array
    {
        return [
            $score >= (int) $this->config->get('flag_threshold') && (bool) $this->config->get('auto_flag'),
            $score >= (int) $this->config->get('spam_threshold') && (bool) $this->config->get('auto_unapprove'),
        ];
    }

    /**
     * @param array{spam: bool, confidence: int, reason: string} $verdict
     */
    protected function flag(Post $post, int $total, array $verdict): void
    {
        $line = '[AI Spam Check] '.AiDetector::reason($verdict).($verdict['reason'] === '' ? '' : ": {$verdict['reason']}");
        $existing = Flag::query()->where('post_id', $post->id)->where('type', 'spam')->first();

        if ($existing !== null) {
            $existing->reason = (string) $total;
            $existing->reason_detail = trim($existing->reason_detail."\n".$line);
            $existing->save();

            return;
        }

        $actor = $this->flagAccount->resolve();

        if ($actor === null) {
            return;
        }

        $flag = new Flag();
        $flag->type = 'spam';
        $flag->user_id = $actor->id;
        $flag->post_id = $post->id;
        $flag->reason = (string) $total;
        $flag->reason_detail = $line;
        $flag->created_at = Carbon::now();
        $flag->save();

        $this->events->dispatch(new PostWasFlaggedAsSpam($post, $total, $line));
    }

    protected function approvalFlag(Post $post): void
    {
        $flag = new Flag();
        $flag->type = 'approval';
        $flag->post_id = $post->id;
        $flag->created_at = Carbon::now();
        $flag->save();
    }

    /**
     * Publishes a held post as flarum/approval would, so its notifications go out then, unless
     * something other than these checks holds it too.
     */
    protected function approve(Post $post): void
    {
        if ($post->is_approved || $this->heldByOthers($post) || $this->titleHolds($post) || ($actor = $this->flagAccount->resolve()) === null) {
            return;
        }

        $post->is_approved = true;
        $post->save();

        self::$releasing[$post->id] = true;

        try {
            $this->events->dispatch(new PostWasApproved($post, $actor));
        } finally {
            unset(self::$releasing[$post->id]);
        }
    }

    /**
     * On the sync queue the verdict comes before the discussion's Started event, whose title check
     * would then hold a discussion this had already published.
     */
    protected function titleHolds(Post $post): bool
    {
        if ($post->number !== 1 || $post->discussion === null || $post->user === null) {
            return false;
        }

        $discussion = $post->discussion;

        return $this->analyzer->analyze((string) $discussion->title, $post->user, [
            'type' => 'discussion_title',
            'discussion_id' => $discussion->id,
            'ignore_detectors' => [AiDetector::class],
        ])->shouldUnapprove();
    }

    /**
     * Hides a new post the verdict carried over the spam threshold, as the checks would have had
     * the verdict come in time. The reverse of flarum/approval's UpdateDiscussionAfterPostApproval.
     */
    protected function unapprove(Post $post): void
    {
        $post->is_approved = false;
        $post->save();

        $discussion = $post->discussion;
        $discussion->refreshCommentCount();
        $discussion->refreshLastPost();
        $discussion->refreshParticipantCount();
        $counted = ! $discussion->is_private && $discussion->hidden_at === null;

        if ($post->number === 1) {
            $discussion->is_approved = false;
            $discussion->afterSave(fn () => $discussion->user?->refreshDiscussionCount()->save());
        }

        $discussion->save();

        // flarum/tags counted the discussion when it started, and approving it later counts it again.
        if ($post->number === 1 && $counted && $this->extensions->isEnabled('flarum-tags')) {
            foreach (Tag::query()->whereHas('discussions', fn ($query) => $query->whereKey($discussion->id))->get() as $tag) {
                $tag->discussion_count = max(0, $tag->discussion_count - 1);
                $tag->refreshLastPostedDiscussion()->save();
            }
        }

        if ($post->user) {
            $post->user->refreshCommentCount();
            $post->user->save();
        }
    }
}
