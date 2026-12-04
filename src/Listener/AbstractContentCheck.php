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
use Flarum\Discussion\Discussion;
use Flarum\Flags\Flag;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\AntiSpam\ContentFilter\AnalysisResult;
use FoF\AntiSpam\ContentFilter\Analyzer;
use FoF\AntiSpam\ContentFilter\ConfigurationManager;
use FoF\AntiSpam\ContentFilter\FlagAccount;
use FoF\AntiSpam\Event\PostWasFlaggedAsSpam;
use FoF\AntiSpam\Model\PostCheck;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Log\LoggerInterface;

abstract class AbstractContentCheck
{
    public function __construct(
        protected Analyzer $analyzer,
        protected LoggerInterface $log,
        protected SettingsRepositoryInterface $settings,
        protected ConfigurationManager $config,
        protected Dispatcher $events,
        protected FlagAccount $flagAccount
    ) {
    }

    abstract public function subscribe(Dispatcher $events): void;

    /**
     * Check if actor is staff and should be exempt from spam checks.
     */
    protected function isStaff(User $actor): bool
    {
        return $actor->isAdmin() || $actor->can('discussion.hide');
    }

    /**
     * Check if we should skip analysis (empty content).
     */
    protected function shouldSkipAnalysis(string $content): bool
    {
        return empty(trim($content));
    }

    /**
     * Check if analysis result should be acted upon (non-zero score).
     */
    protected function shouldProcessResult(AnalysisResult $result): bool
    {
        return $result->getTotalScore() > 0;
    }

    /**
     * Log spam detection with context.
     *
     * @param User $actor
     * @param AnalysisResult $result
     * @param string $contentType Type of content (e.g., 'post', 'discussion title')
     * @param array<string, mixed> $extraContext Additional context to log
     */
    protected function logSpamDetection(
        User $actor,
        AnalysisResult $result,
        string $contentType,
        array $extraContext = []
    ): void {
        $this->log->info(
            "[FoF Anti Spam] Spam indicators detected in {$contentType} by user {$actor->username} (ID: {$actor->id})",
            array_merge([
                'spam_score' => $result->getTotalScore(),
                'reasons' => $result->getAllReasons(),
                'will_flag' => $result->shouldFlag(),
                'will_unapprove' => $result->shouldUnapprove(),
            ], $extraContext)
        );
    }

    /**
     * Check if a post already has a spam flag.
     */
    protected function isAlreadyFlaggedForSpam(int $postId): bool
    {
        $existingFlag = Flag::where('post_id', $postId)
            ->where('type', 'spam')
            ->first();

        return $existingFlag !== null;
    }

    /**
     * Create a spam flag on a post.
     *
     * @param Post $post
     * @param AnalysisResult $result
     * @param string|null $reasonPrefix Optional prefix for the reason (e.g., "in discussion title")
     */
    protected function createSpamFlag(
        Post $post,
        AnalysisResult $result,
        ?string $reasonPrefix = null
    ): void {
        $systemActor = $this->getSystemActor();
        if (! $systemActor) {
            // If no system actor is available, skip flagging
            return;
        }

        $reasonDetail = implode("\n", $result->getFlagReasons());
        if ($reasonPrefix) {
            $reasonDetail = "Detected {$reasonPrefix}:\n\n".$reasonDetail;
        }

        $this->flag(
            $systemActor,
            $post,
            $result->getTotalScore(),
            $reasonDetail
        );
    }

    /**
     * Create a flag on a post directly in the database.
     *
     * Note: We use type='spam' for automatic spam detection flags.
     * This is displayed via our custom frontend extension (addSpamFlagType.tsx).
     */
    protected function flag(User $actor, Post $post, int $score, string $reasonDetail): void
    {
        $flag = new Flag();
        $flag->type = 'spam';
        $flag->user_id = $actor->id;
        $flag->post_id = $post->id;
        $flag->reason = (string) $score;
        $flag->reason_detail = $reasonDetail;
        $flag->created_at = Carbon::now();

        $flag->save();

        // The flag row is not a durable record of this: flarum/flags deletes it when the flag
        // is dismissed, and again when the post is deleted. Announce the flagging so anything
        // that wants a lasting count — the audit log, the dashboard — can keep one.
        $this->events->dispatch(new PostWasFlaggedAsSpam($post, $score, $reasonDetail));
    }

    /**
     * Unapprove content (post or discussion).
     *
     * A post is unapproved in memory: Post\Event\Saving fires before the row is written. When the
     * post opens a discussion the discussion is unapproved too — otherwise the post is held for
     * approval but the thread stays publicly visible. This mirrors core approval's
     * UnapproveNewContent. The post number isn't reliably set until the row is saved, so the
     * discussion is unapproved in an afterSave hook.
     *
     * A discussion is unapproved and saved straight away: Discussion\Event\Started is released
     * *after* the discussion row has been written, and DiscussionResource::saveModel() then
     * refreshes the model from the database, so an in-memory change would be discarded twice
     * over. Its first post goes down with it, otherwise approving the discussion later would
     * restore a post nobody ever reviewed.
     */
    protected function unapprove(Discussion|Post $entity): void
    {
        $entity->is_approved = false;

        if ($entity instanceof Post) {
            $entity->afterSave(function (Post $post) {
                if ($post->number == 1 && $post->discussion && $post->discussion->is_approved) {
                    $post->discussion->is_approved = false;
                    $post->discussion->save();
                }
            });

            return;
        }

        if (! $entity->exists) {
            return;
        }

        $entity->save();

        $firstPost = $entity->firstPost;

        if ($firstPost && $firstPost->is_approved) {
            $firstPost->is_approved = false;
            $firstPost->save();
        }
    }

    /**
     * Records that the checks caught a post, crediting the AI when the rules alone would have
     * let it through.
     */
    protected function recordCatch(int $postId, int $discussionId, AnalysisResult $result): void
    {
        $rules = 0;
        $ai = null;

        foreach ($result->getDetectorScores() as $score) {
            if (($score->getMetadata()['detector'] ?? null) === 'ai') {
                $ai = $score;
            } else {
                $rules += $score->getScore();
            }
        }

        $rulesAlone = ($rules >= (int) $this->config->get('flag_threshold') && $this->config->get('auto_flag'))
            || ($rules >= (int) $this->config->get('spam_threshold') && $this->config->get('auto_unapprove'));

        $check = PostCheck::forPost($postId, $discussionId);
        $check->markCaught($rulesAlone ? PostCheck::CAUGHT_BY_RULES : PostCheck::CAUGHT_BY_AI);

        if ($ai !== null) {
            $check->ai_verdict = PostCheck::VERDICT_SPAM;
            $check->ai_confidence = (int) ($ai->getMetadata()['confidence'] ?? 0);
            $check->judged_at = Carbon::now();
        }

        $check->save();
    }

    /**
     * The account automatic flags are raised by. See FlagAccount.
     */
    protected function getSystemActor(): ?User
    {
        $chosen = $this->flagAccount->chosen();

        if ($chosen !== null) {
            return $chosen;
        }

        $admin = $this->flagAccount->firstAdmin();

        // Left alone, the setting means the first admin. Only an account that was chosen and has
        // since gone is worth an admin's attention.
        if ($admin !== null && ($chosenId = $this->flagAccount->chosenId()) !== null) {
            $this->log->warning("[FoF Anti Spam] The account chosen to raise spam flags (ID {$chosenId}) does not exist; administrator {$admin->id} raised it instead.");
        }

        return $admin;
    }
}
