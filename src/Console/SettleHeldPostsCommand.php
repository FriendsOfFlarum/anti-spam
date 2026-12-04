<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Console;

use Carbon\Carbon;
use Flarum\Console\AbstractCommand;
use Flarum\Post\Post;
use FoF\AntiSpam\Ai\PostJudgement;
use FoF\AntiSpam\Model\PostCheck;

class SettleHeldPostsCommand extends AbstractCommand
{
    /**
     * Long enough to compare a quarter with the one before it.
     */
    public const int KEEP_CHECKS_DAYS = 365;

    public function __construct(
        protected PostJudgement $judgement
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('fof:anti-spam:settle-held-posts')
            ->setDescription('Publish posts held for an AI verdict that never came, and delete old post check records.');
    }

    protected function fire(): int
    {
        $checks = PostCheck::query()
            ->where('held', true)
            ->where('ai_verdict', PostCheck::VERDICT_PENDING)
            ->where('created_at', '<', Carbon::now()->subMinutes(PostJudgement::HOLD_MINUTES))
            ->get()
            ->keyBy('post_id');

        $posts = Post::query()->with(['discussion', 'user'])->whereIn('id', $checks->keys())->where('is_approved', false)->whereNull('hidden_at')->get();
        $posts->each(fn (Post $post) => $this->judgement->release($post, $checks[$post->id]));

        $pruned = PostCheck::query()->where('created_at', '<', Carbon::now()->subDays(self::KEEP_CHECKS_DAYS))->delete();

        $this->info("Released {$posts->count()} held posts and deleted {$pruned} old post checks.");

        return 0;
    }
}
