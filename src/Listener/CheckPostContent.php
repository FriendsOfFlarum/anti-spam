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
use Flarum\Discussion\Event\Started;
use Flarum\Flags\Flag;
use Flarum\Post\Event\Posted;
use Flarum\Post\Event\Revised;
use Flarum\Post\Event\Saving;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\AntiSpam\Ai\PostJudgement;
use FoF\AntiSpam\ContentFilter\AnalysisResult;
use FoF\AntiSpam\ContentFilter\Analyzer;
use FoF\AntiSpam\ContentFilter\ConfigurationManager;
use FoF\AntiSpam\ContentFilter\FlagAccount;
use FoF\AntiSpam\ContentFilter\MonitoredUsers;
use FoF\AntiSpam\Job\JudgePost;
use FoF\AntiSpam\Model\PostCheck;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;
use Psr\Log\LoggerInterface;

/**
 * Checks post content for spam when created or edited.
 */
class CheckPostContent extends AbstractContentCheck
{
    /**
     * @var array<int, AnalysisResult>
     */
    private array $pendingAnalysis = [];

    /**
     * Edits re-checked, for a note on a flag the post already has. Null when the account is no
     * longer monitored, so a clean result would say nothing about the edit.
     *
     * @var array<int, AnalysisResult|null>
     */
    private array $pendingEdits = [];

    /**
     * @var array<int, array{result: AnalysisResult, judge: bool, held: bool, new: bool, actor: int}>
     */
    private array $pendingChecks = [];

    /**
     * @var array<int, array{0: JudgePost, 1: Post}>
     */
    private array $openingPosts = [];

    /**
     * Edit notes kept on a flag besides what first raised it, so a run of edits cannot grow it
     * without limit.
     */
    private const int KEPT_EDIT_NOTES = 5;

    private const int EDIT_NOTE_LENGTH = 2000;

    private const string EDIT_NOTE_SEPARATOR = "\n\nEdited ";

    public function __construct(
        Analyzer $analyzer,
        LoggerInterface $log,
        SettingsRepositoryInterface $settings,
        ConfigurationManager $config,
        Dispatcher $events,
        FlagAccount $flagAccount,
        protected PostJudgement $judgement,
        protected Queue $queue
    ) {
        parent::__construct($analyzer, $log, $settings, $config, $events, $flagAccount);
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Saving::class, [$this, 'analyzePost']);
        $events->listen(Posted::class, [$this, 'recordResults']);
        $events->listen(Revised::class, [$this, 'recordResults']);
        $events->listen(Started::class, [$this, 'judgeOpeningPost']);
    }

    public function analyzePost(Saving $event): void
    {
        $post = $event->post;
        $actor = $event->actor;

        // Only check comment posts (or posts without type set yet - new posts)
        if ($post->type !== null && $post->type !== 'comment') {
            return;
        }

        // Only check on creation or when content is modified
        if ($post->exists && ! $post->isDirty('content')) {
            return;
        }

        // Don't check if actor is staff
        if ($this->isStaff($actor)) {
            return;
        }

        // Get the post content
        $content = $post->content ?? '';

        if ($this->shouldSkipAnalysis($content)) {
            return;
        }

        // Analyze content
        $context = [
            'type' => 'post',
            'post_id' => $post->id,
            'discussion_id' => $post->discussion_id,
            // Not always the actor: someone allowed to edit others' posts may be editing it.
            'author_id' => $post->user_id,
            // As stored, for comparing with stored posts: the source above has been through
            // every formatter extension's unparse, which rewrites some of it.
            'parsed_content' => $post->getAttributes()['content'] ?? null,
            'original_parsed_content' => $post->exists ? $post->getRawOriginal('content') : null,
        ];

        $result = $this->analyzer->analyze($content, $actor, $context);

        // A filter switched off checked nothing, so it has nothing to add to a flag.
        if ($post->exists && $this->config->isEnabled()) {
            $monitored = (new MonitoredUsers($this->config))->shouldMonitor($actor);
            $this->pendingEdits[spl_object_id($post)] = $monitored ? $result : null;
        }

        $waiting = $post->exists && $post->is_approved === false
            && PostCheck::query()->where('post_id', $post->id)->where('held', true)->exists();
        $judge = (bool) $this->judgement->detector()?->wouldJudge($actor, [
            'score_so_far' => $result->getTotalScore(),
            'own_hold' => $waiting,
            // Readers may have seen a published post, and replied to it.
            'can_hide' => (! $post->exists && $post->is_approved !== false) || $waiting,
        ] + $context);
        $held = $judge && ! $post->exists && $this->shouldHold($post, $result, $context);

        if ($held) {
            $this->unapprove($post);

            // No author, like core approval's own flag: nobody raised it.
            $post->afterSave(function (Post $post) {
                $flag = new Flag();
                $flag->type = PostJudgement::FLAG_TYPE;
                $flag->post_id = $post->id;
                $flag->created_at = Carbon::now();
                $flag->save();
            });
        }

        if ($judge || $result->shouldFlag() || $result->shouldUnapprove()) {
            $this->pendingChecks[spl_object_id($post)] = ['result' => $result, 'judge' => $judge, 'held' => $held, 'new' => ! $post->exists, 'actor' => $actor->id];
        }

        // No spam indicators detected at all
        if (! $this->shouldProcessResult($result)) {
            return;
        }

        // Log spam detection
        $this->logSpamDetection($actor, $result, 'post');

        // Store analysis for after save (needed for flagging)
        $this->pendingAnalysis[spl_object_id($post)] = $result;

        // Take approval action immediately (before save)
        if ($result->shouldUnapprove()) {
            $this->unapprove($post);
        }
    }

    public function recordResults(Posted|Revised $event): void
    {
        $post = $event->post;
        $objectId = spl_object_id($post);

        $this->flagResult($post, $objectId);

        // After the rules' flag, which the verdict's reason is added to.
        if (isset($this->pendingChecks[$objectId])) {
            $this->recordCheck($post, $this->pendingChecks[$objectId]);
            unset($this->pendingChecks[$objectId]);
        }
    }

    private function flagResult(Post $post, int $objectId): void
    {
        // An edit of a post already flagged goes on that flag: what first tripped it stays, for
        // the moderator to judge, and what the edit left is added beneath it.
        if (array_key_exists($objectId, $this->pendingEdits)) {
            $edit = $this->pendingEdits[$objectId];
            unset($this->pendingEdits[$objectId]);

            $flag = Flag::where('post_id', $post->id)->where('type', 'spam')->first();

            if ($flag) {
                unset($this->pendingAnalysis[$objectId]);
                $flag->reason_detail = self::withEditNote((string) $flag->reason_detail, $edit);
                $flag->save();

                return;
            }

            // Just looked for one, so there is no need to ask again before flagging.
            $result = $this->pendingAnalysis[$objectId] ?? null;
            unset($this->pendingAnalysis[$objectId]);

            if ($result?->shouldFlag()) {
                $this->createSpamFlag($post, $result);
            }

            return;
        }

        // Check if we have pending analysis for this post
        if (! isset($this->pendingAnalysis[$objectId])) {
            return;
        }

        $result = $this->pendingAnalysis[$objectId];
        unset($this->pendingAnalysis[$objectId]);

        // Create flag if needed (requires post ID)
        if ($result->shouldFlag()) {
            $this->flagPost($post, $result);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function shouldHold(Post $post, AnalysisResult $result, array $context): bool
    {
        if (! $this->config->get('ai_hold') || ! $this->config->get('auto_unapprove') || $post->is_approved === false) {
            return false;
        }

        return $result->getTotalScore() + (int) $this->judgement->detector()?->maxScore($context) >= (int) $this->config->get('spam_threshold');
    }

    /**
     * @return array{0: int, 1: bool} What the other detectors scored, and whether the post was
     *                                held for following a held one.
     */
    protected function splitFollowUp(AnalysisResult $result): array
    {
        $evidence = 0;
        $followUp = false;

        foreach ($result->getDetectorScores() as $score) {
            if (($score->getMetadata()['detector'] ?? null) === 'held_before') {
                $followUp = true;
            } else {
                $evidence += $score->getScore();
            }
        }

        return [min(100, $evidence), $followUp];
    }

    protected function wouldAct(int $score): bool
    {
        return ($score >= (int) $this->config->get('flag_threshold') && $this->config->get('auto_flag'))
            || ($score >= (int) $this->config->get('spam_threshold') && $this->config->get('auto_unapprove'));
    }

    /**
     * @param array{result: AnalysisResult, judge: bool, held: bool, new: bool, actor: int} $pending
     */
    protected function recordCheck(Post $post, array $pending): void
    {
        $result = $pending['result'];
        $check = PostCheck::forPost($post->id, $post->discussion_id, $post->user_id);
        $check->rules_score = $result->getTotalScore();
        $check->held = $check->held || $pending['held'];

        // As analyzePost(): a zero score takes no action, even with a threshold of 0.
        if ($result->getTotalScore() > 0 && ($result->shouldFlag() || $result->shouldUnapprove())) {
            [$evidence, $followUp] = $this->splitFollowUp($result);

            if ($evidence > 0 && $this->wouldAct($evidence)) {
                $check->markCaught(PostCheck::CAUGHT_BY_RULES);
            } elseif ($followUp) {
                $check->markCaught(PostCheck::CAUGHT_BY_FOLLOW_UP);
            }
        }

        if ($pending['judge']) {
            $check->ai_verdict = PostCheck::VERDICT_PENDING;
            $check->ai_confidence = null;
        }

        $check->save();

        if (! $pending['judge']) {
            return;
        }

        // A held post may only be hidden while it waits: once the sweep has published it, a
        // late verdict only flags it.
        $job = new JudgePost($post->id, $result->getTotalScore(), $pending['new'] && ! $pending['held'], PostJudgement::contentHash($post), $pending['actor']);

        // After flarum/tags has counted the discussion on Started: on the sync queue the verdict
        // would otherwise land first, and tags would count it from a stale model.
        if ($pending['new'] && $post->number === 1) {
            $this->openingPosts[$post->id] = [$job, $post];

            return;
        }

        $this->dispatchJudgement($job, $post);
    }

    public function judgeOpeningPost(Started $event): void
    {
        $postId = $event->discussion->first_post_id;

        if ($postId === null || ! isset($this->openingPosts[$postId])) {
            return;
        }

        [$job, $post] = $this->openingPosts[$postId];
        unset($this->openingPosts[$postId]);

        $this->dispatchJudgement($job, $post);

        if ($this->queue instanceof SyncQueue) {
            $event->discussion->is_approved = $post->is_approved;
            $event->discussion->syncOriginalAttribute('is_approved');
        }
    }

    protected function dispatchJudgement(JudgePost $job, Post $post): void
    {
        $this->queue->push($job);

        // The sync queue judged it in this request, after the API loaded the post it returns.
        if ($this->queue instanceof SyncQueue) {
            $post->is_approved = (bool) Post::query()->whereKey($post->id)->value('is_approved');
            $post->syncOriginalAttribute('is_approved');
        }
    }

    /**
     * A flag's detail with a note on an edit's re-check added, keeping what first raised the
     * flag and the latest few notes.
     */
    protected static function withEditNote(string $detail, ?AnalysisResult $edit): string
    {
        $time = Carbon::now('UTC')->format('Y-m-d H:i').' UTC';

        $note = match (true) {
            $edit === null => "{$time}: not re-checked, the editing account is no longer monitored",
            // Only the post's text is checked again: not a discussion title the flag may be about,
            // nor the posting rate, which is judged when a post is made.
            $edit->getTotalScore() === 0 => "{$time}: the edited text trips no content check",
            default => "{$time}, score {$edit->getTotalScore()}:\n".implode("\n", $edit->getFlagReasons()),
        };

        // A note per matching pattern could otherwise add up, over a few edits, to more than the
        // column holds.
        if (mb_strlen($note) > self::EDIT_NOTE_LENGTH) {
            $note = mb_substr($note, 0, self::EDIT_NOTE_LENGTH).'…';
        }

        $parts = explode(self::EDIT_NOTE_SEPARATOR, $detail);
        $original = array_shift($parts);
        $notes = array_slice([...$parts, $note], -self::KEPT_EDIT_NOTES);

        return $original.self::EDIT_NOTE_SEPARATOR.implode(self::EDIT_NOTE_SEPARATOR, $notes);
    }

    /**
     * Create a moderation flag.
     */
    private function flagPost(Post $post, AnalysisResult $result): void
    {
        if ($this->isAlreadyFlaggedForSpam($post->id)) {
            return;
        }

        $this->createSpamFlag($post, $result);
    }
}
