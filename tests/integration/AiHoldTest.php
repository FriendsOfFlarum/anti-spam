<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Tests\integration;

use Carbon\Carbon;
use Flarum\Ai\Testing\InteractsWithAi;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Flags\Flag;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\User\User;
use FoF\AntiSpam\Ai\PostJudgement;
use FoF\AntiSpam\Ai\SpamCheck;
use FoF\AntiSpam\ContentFilter\Detectors\AiDetector;
use FoF\AntiSpam\Event\PostWasFlaggedAsSpam;
use FoF\AntiSpam\Extend\ContentFilter;
use FoF\AntiSpam\Job\JudgePost;
use FoF\AntiSpam\Model\PostCheck;
use FoF\AntiSpam\Tests\fixtures\ZebraDetector;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class AiHoldTest extends ConsoleTestCase
{
    use InteractsWithAi;

    private const SPAM = ['spam' => true, 'confidence' => 92, 'reason' => 'Advertises an online casino.'];

    private const HAM = ['spam' => false, 'confidence' => 95, 'reason' => 'A question about the topic.'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'flarum-ai', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'new_user', 'email' => 'new@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()],
                ['id' => 4, 'username' => 'old_user', 'email' => 'old@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()->subYear(), 'comment_count' => 100],
            ],
            Discussion::class => [
                // Started by the new member, so the AI's word alone may hide their replies in it.
                ['id' => 1, 'title' => 'Choosing a bike', 'created_at' => Carbon::now()->subYear(), 'user_id' => 3, 'first_post_id' => 1, 'comment_count' => 1, 'is_approved' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Which bike?</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subYear(), 'is_approved' => 1],
            ],
            'group_permission' => [
                ['permission' => 'discussion.flagPosts', 'group_id' => Group::MEMBER_ID],
                // Core's flood limit would refuse an edit straight after the post.
                ['permission' => 'postWithoutThrottle', 'group_id' => Group::MEMBER_ID],
            ],
        ]);

        $this->aiConnection();
        $this->enableAiFeature(AiDetector::FEATURE);
    }

    /**
     * @param array<int, array<string, mixed>>|\Closure $responses
     */
    private function fake(array|\Closure $responses): void
    {
        $this->app()->getContainer()->make(Cache::class)->flush();

        SpamCheck::fake($responses);
    }

    private function reply(int $userId, string $content = 'Try the one with disc brakes.'): Post
    {
        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => $userId,
            'json' => ['data' => [
                'type' => 'posts',
                'attributes' => ['content' => $content],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
            ]],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        return Post::where('user_id', $userId)->orderBy('id', 'desc')->firstOrFail();
    }

    private function patchPost(int $postId, array $attributes, int $as = 1): void
    {
        $response = $this->send($this->request('PATCH', "/api/posts/$postId", [
            'authenticatedAs' => $as,
            'json' => ['data' => ['type' => 'posts', 'id' => (string) $postId, 'attributes' => $attributes]],
        ]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * The post as the model saw it while it was being judged.
     *
     * @param array<string, mixed> $verdict
     * @param array<string, mixed> $seen
     */
    private function fakeWatching(array $verdict, array &$seen): void
    {
        $this->fake(function () use ($verdict, &$seen) {
            $post = Post::query()->orderBy('id', 'desc')->first();
            $seen = [
                'approved' => (bool) $post->is_approved,
                'waiting' => Flag::where('post_id', $post->id)->where('type', PostJudgement::FLAG_TYPE)->exists(),
                'first_post_id' => $post->discussion->first_post_id,
            ];

            return $verdict;
        });
    }

    private function hold(int $aiScore = 50): void
    {
        $this->setting('fof-anti-spam.content-filter.ai_hold', true);
        $this->setting('fof-anti-spam.content-filter.ai_score', $aiScore);
    }

    private function check(Post $post): PostCheck
    {
        return PostCheck::where('post_id', $post->id)->firstOrFail();
    }

    #[Test]
    public function a_new_discussion_is_judged_once_it_has_been_created()
    {
        $seen = [];
        $this->fakeWatching(self::HAM, $seen);

        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'Huge casino bonus', 'content' => 'Free spins for new players.']]],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull($seen['first_post_id'] ?? null, 'The model was asked before the discussion was committed.');
    }

    #[Test]
    public function a_post_the_verdict_could_hide_waits_for_it_and_is_published_when_cleared()
    {
        $this->hold();
        $seen = [];
        $this->fakeWatching(self::HAM, $seen);

        $post = $this->reply(3);

        $this->assertSame(['approved' => false, 'waiting' => true], array_slice($seen, 0, 2));
        $this->assertTrue((bool) $post->is_approved);
        $this->assertFalse(Flag::where('post_id', $post->id)->exists());
        $this->assertSame(PostCheck::VERDICT_CLEAN, $this->check($post)->ai_verdict);
        $this->assertFalse($this->check($post)->held);
        $this->assertNotNull($this->check($post)->judged_at);
    }

    #[Test]
    public function a_held_post_judged_spam_stays_hidden_and_is_flagged()
    {
        $this->hold();
        $this->fake([self::SPAM]);

        $post = $this->reply(3);

        $this->assertFalse((bool) $post->is_approved);
        $this->assertFalse(Flag::where('post_id', $post->id)->where('type', PostJudgement::FLAG_TYPE)->exists());
        $flag = Flag::where('post_id', $post->id)->where('type', 'spam')->firstOrFail();
        $this->assertStringContainsString('Advertises an online casino.', $flag->reason_detail);
        $this->assertSame(PostCheck::CAUGHT_BY_AI, $this->check($post)->caught_by);
    }

    #[Test]
    public function nothing_waits_when_the_verdict_could_only_flag()
    {
        $this->hold(30);
        $this->setting('fof-anti-spam.content-filter.ai_hide_confidence', 0);
        $seen = [];
        $this->fakeWatching(self::SPAM, $seen);

        $post = $this->reply(3);

        $this->assertTrue($seen['approved']);
        $this->assertTrue((bool) $post->is_approved);
        $this->assertNotNull(Flag::where('post_id', $post->id)->where('type', 'spam')->first());
    }

    #[Test]
    public function without_the_hold_a_new_post_the_verdict_carries_over_the_threshold_is_hidden_afterwards()
    {
        $this->setting('fof-anti-spam.content-filter.ai_hold', false);
        $this->setting('fof-anti-spam.content-filter.ai_score', 50);
        $seen = [];
        $this->fakeWatching(self::SPAM, $seen);

        $post = $this->reply(3);

        $this->assertTrue($seen['approved']);
        $this->assertFalse((bool) $post->is_approved);
    }

    #[Test]
    public function an_edit_the_verdict_carries_over_the_threshold_is_only_flagged()
    {
        $this->setting('fof-anti-spam.content-filter.ai_score', 50);
        $this->fake([self::HAM, self::SPAM]);
        $post = $this->reply(3);

        $this->patchPost($post->id, ['content' => 'Now with a link to my casino'], 3);

        $this->assertTrue((bool) $post->fresh()->is_approved);
        $this->assertNotNull(Flag::where('post_id', $post->id)->where('type', 'spam')->first());
    }

    #[Test]
    public function a_held_post_is_published_when_no_verdict_comes()
    {
        $this->hold();
        $this->fake(fn () => throw new RuntimeException('The provider is down'));

        $post = $this->reply(3);

        $this->assertTrue((bool) $post->is_approved);
        $this->assertSame(PostCheck::VERDICT_UNANSWERED, $this->check($post)->ai_verdict);
    }

    #[Test]
    public function a_post_still_waiting_after_the_hold_is_published_by_the_scheduled_command()
    {
        $post = $this->heldPost(Carbon::now()->subMinutes(PostJudgement::HOLD_MINUTES + 1));
        $recent = $this->heldPost(Carbon::now());

        $this->runCommand(['command' => 'fof:anti-spam:settle-held-posts']);

        $this->assertTrue((bool) $post->fresh()->is_approved);
        $this->assertFalse(Flag::where('post_id', $post->id)->exists());
        $this->assertFalse((bool) $recent->fresh()->is_approved);
    }

    #[Test]
    public function a_verdict_never_undoes_a_moderator_who_approved_the_post_while_it_waited()
    {
        $this->setting('fof-anti-spam.content-filter.ai_score', 50);
        $post = $this->heldPost(Carbon::now());

        $this->patchPost($post->id, ['isApproved' => true]);
        $this->fake([self::SPAM]);
        $this->app()->getContainer()->make(PostJudgement::class)->judge($post->id, 0, true, PostJudgement::contentHash($post->fresh()));

        $this->assertTrue((bool) $post->fresh()->is_approved);
        $this->assertNotNull(Flag::where('post_id', $post->id)->where('type', 'spam')->first());
    }

    #[Test]
    public function dismissing_the_waiting_flag_still_lets_the_verdict_publish_the_post()
    {
        $post = $this->heldPost(Carbon::now());

        $response = $this->send($this->request('DELETE', "/api/posts/{$post->id}/flags", ['authenticatedAs' => 1]));
        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());

        $this->fake([self::HAM]);
        $this->app()->getContainer()->make(PostJudgement::class)->judge($post->id, 0, true, PostJudgement::contentHash($post));

        $this->assertTrue((bool) $post->fresh()->is_approved);
    }

    #[Test]
    public function a_post_whose_waiting_flag_was_dismissed_is_still_published_when_no_verdict_comes()
    {
        $post = $this->heldPost(Carbon::now()->subMinutes(PostJudgement::HOLD_MINUTES + 1));
        Flag::where('post_id', $post->id)->delete();

        $this->runCommand(['command' => 'fof:anti-spam:settle-held-posts']);

        $this->assertTrue((bool) $post->fresh()->is_approved);
    }

    #[Test]
    public function a_cleared_post_something_else_holds_stays_held()
    {
        $post = $this->heldPost(Carbon::now());
        Flag::unguarded(fn () => Flag::create(['post_id' => $post->id, 'type' => 'approval', 'created_at' => Carbon::now()]));

        $this->fake([self::HAM]);
        $this->app()->getContainer()->make(PostJudgement::class)->judge($post->id, 0, true, PostJudgement::contentHash($post));

        $this->assertFalse((bool) $post->fresh()->is_approved);
        $this->assertTrue(Flag::where('post_id', $post->id)->where('type', 'approval')->exists());
    }

    #[Test]
    public function a_post_caught_by_the_rules_is_recorded_as_such_and_releasing_it_is_not_a_moderators_decision()
    {
        $this->extend((new ContentFilter())->detector(ZebraDetector::class)->spamScoreThreshold(70));
        $this->hold(AiDetector::DEFAULT_SCORE);
        $this->fake([self::HAM]);

        $post = $this->reply(3, 'I saw a zebra today.');

        $this->assertTrue((bool) $post->is_approved);
        $check = $this->check($post);
        $this->assertSame(PostCheck::CAUGHT_BY_RULES, $check->caught_by);
        $this->assertNull($check->outcome);
    }

    #[Test]
    public function a_moderator_dismissing_the_flag_overturns_the_catch()
    {
        $this->fake([self::SPAM]);
        $post = $this->reply(3);

        $response = $this->send($this->request('DELETE', "/api/posts/{$post->id}/flags", ['authenticatedAs' => 1]));

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(PostCheck::OUTCOME_OVERTURNED, $this->check($post)->outcome);
    }

    #[Test]
    public function a_moderator_hiding_the_post_confirms_the_catch()
    {
        $this->fake([self::SPAM]);
        $post = $this->reply(3);

        $this->patchPost($post->id, ['isHidden' => true]);

        $this->assertSame(PostCheck::OUTCOME_CONFIRMED, $this->check($post)->outcome);
    }

    #[Test]
    public function marking_the_author_as_a_spammer_confirms_their_caught_posts()
    {
        $this->fake([self::SPAM]);
        $post = $this->reply(3);

        $response = $this->send($this->request('POST', '/api/users/3/spamblock', ['authenticatedAs' => 1]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(PostCheck::OUTCOME_CONFIRMED, $this->check($post)->outcome);
    }

    #[Test]
    public function an_author_hiding_their_own_post_decides_nothing()
    {
        $this->setting('fof-anti-spam.content-filter.auto_unapprove', false);
        $this->fake([self::SPAM]);
        $post = $this->reply(3);

        $this->app()->getContainer()->make(\Illuminate\Contracts\Events\Dispatcher::class)
            ->dispatch(new \Flarum\Post\Event\Hidden($post, User::find(3)));

        $this->assertNull($this->check($post)->outcome);
    }

    #[Test]
    public function a_spam_flag_from_a_member_is_a_catch_and_notes_what_the_ai_said()
    {
        $this->fake([self::HAM]);
        $post = $this->reply(3);

        $response = $this->send($this->request('POST', '/api/flags', [
            'authenticatedAs' => 4,
            'json' => ['data' => [
                'type' => 'flags',
                'attributes' => ['reason' => 'spam'],
                'relationships' => ['post' => ['data' => ['type' => 'posts', 'id' => (string) $post->id]]],
            ]],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $check = $this->check($post);
        $this->assertSame(PostCheck::CAUGHT_BY_MEMBERS, $check->caught_by);
        $this->assertSame(PostCheck::VERDICT_CLEAN, $check->ai_verdict);
    }

    #[Test]
    public function a_discussion_whose_title_the_rules_hold_is_not_published_by_a_clean_verdict()
    {
        $this->extend((new ContentFilter())->detector(ZebraDetector::class));
        $this->hold();
        $this->fake([self::HAM]);

        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'A zebra for sale', 'content' => 'Ask me anything.']]],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $discussion = Discussion::findOrFail(json_decode((string) $response->getBody(), true)['data']['id']);
        $this->assertFalse((bool) $discussion->is_approved);
        $this->assertFalse((bool) $discussion->firstPost->is_approved);
    }

    #[Test]
    public function a_post_held_for_its_email_domain_is_not_published_by_a_clean_verdict()
    {
        $this->setting('fof-anti-spam.content-filter.held_email_domains', 'machine.local');
        $this->hold();
        $this->fake([self::HAM]);

        $post = $this->reply(3);

        $this->assertFalse((bool) $post->is_approved);
        $this->assertTrue(Flag::where('post_id', $post->id)->where('type', 'held_email_domain')->exists());
    }

    #[Test]
    public function a_new_discussion_held_only_for_the_verdict_is_sent_and_published()
    {
        $this->hold();
        $this->fake([self::HAM]);

        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'Choosing tyres', 'content' => 'Which tyres?']]],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        SpamCheck::assertPrompted(fn () => true);
        $discussion = Discussion::findOrFail(json_decode((string) $response->getBody(), true)['data']['id']);
        $this->assertTrue((bool) $discussion->is_approved);
    }

    #[Test]
    public function a_post_in_a_private_discussion_is_not_sent()
    {
        $this->database()->table('discussions')->where('id', 1)->update(['is_private' => true]);
        $post = $this->heldPost(Carbon::now());

        $this->fake([self::HAM]);
        $this->app()->getContainer()->make(PostJudgement::class)->judge($post->id, 0, true, PostJudgement::contentHash($post));

        SpamCheck::assertNeverPrompted();
    }

    #[Test]
    public function editing_a_post_the_ai_held_does_not_publish_it()
    {
        $this->hold();
        $this->fake([self::SPAM, self::HAM]);
        $post = $this->reply(3);
        $this->assertFalse((bool) $post->is_approved);

        $this->patchPost($post->id, ['content' => 'Just a question about brakes.'], 3);

        $this->assertFalse((bool) $post->fresh()->is_approved);
    }

    #[Test]
    public function an_edit_while_waiting_is_judged_in_its_place()
    {
        $this->hold();
        $post = $this->heldPost(Carbon::now());
        $this->fake([self::SPAM]);

        $this->patchPost($post->id, ['content' => 'Even better odds at my casino'], 3);

        $this->assertFalse((bool) $post->fresh()->is_approved);
        $this->assertNotNull(Flag::where('post_id', $post->id)->where('type', 'spam')->first());
        $this->assertFalse(Flag::where('post_id', $post->id)->where('type', PostJudgement::FLAG_TYPE)->exists());
    }

    #[Test]
    public function editing_a_new_discussion_while_it_waits_is_judged()
    {
        $this->hold();
        $post = $this->heldPost(Carbon::now(), opening: true);
        $this->fake([self::HAM]);

        $this->patchPost($post->id, ['content' => 'Which tyres for winter?'], 3);

        SpamCheck::assertPrompted(fn () => true);
        $this->assertTrue((bool) $post->fresh()->is_approved);
    }

    #[Test]
    public function with_flags_off_only_an_edit_the_verdict_could_still_hide_is_sent()
    {
        $this->hold();
        $this->setting('fof-anti-spam.content-filter.auto_flag', false);
        $waiting = $this->heldPost(Carbon::now());
        $this->fake([self::SPAM]);

        $this->patchPost($waiting->id, ['content' => 'Even better odds at my casino'], 3);

        $this->assertFalse((bool) $waiting->fresh()->is_approved);

        $this->fake([self::HAM]);
        $published = $this->reply(3, 'Disc brakes, definitely.');
        $this->assertTrue((bool) $published->is_approved);
        $this->fake([self::SPAM]);

        $this->patchPost($published->id, ['content' => 'Disc brakes, or my casino.'], 3);

        // The waiting post's edit and the new reply; not the published post's edit.
        SpamCheck::assertPromptedTimes(2);
    }

    #[Test]
    public function a_reply_in_a_private_discussion_is_neither_held_nor_sent()
    {
        // As fof/byobu does for a conversation's recipients.
        $this->extend((new Extend\ModelVisibility(Discussion::class))->scope(fn ($actor, $query) => $query->orWhereRaw('1 = 1'), 'viewPrivate'));
        $this->hold();
        $this->app();
        $this->database()->table('discussions')->where('id', 1)->update(['is_private' => true]);
        $this->fake([self::HAM]);

        $post = $this->reply(3);

        SpamCheck::assertNeverPrompted();
        $this->assertFalse(Flag::where('post_id', $post->id)->where('type', PostJudgement::FLAG_TYPE)->exists());
    }

    #[Test]
    public function a_post_its_author_hid_while_it_waited_is_published_once_restored()
    {
        $post = $this->heldPost(Carbon::now()->subMinutes(PostJudgement::HOLD_MINUTES + 1));

        $this->patchPost($post->id, ['isHidden' => true], 3);
        $this->fake([self::HAM]);
        $this->app()->getContainer()->make(PostJudgement::class)->judge($post->id, 0, false, PostJudgement::contentHash($post));
        $this->assertTrue($this->check($post)->held);

        $this->patchPost($post->id, ['isHidden' => false], 3);
        $this->runCommand(['command' => 'fof:anti-spam:settle-held-posts']);

        $this->assertTrue((bool) $post->fresh()->is_approved);
    }

    #[Test]
    public function a_verdict_that_comes_after_the_hold_was_released_only_flags()
    {
        $this->hold();
        $this->fake(function () {
            $this->database()->table('posts')->orderBy('id', 'desc')->limit(1)->update(['is_approved' => true]);

            return self::SPAM;
        });

        $post = $this->reply(3);

        $this->assertTrue((bool) $post->fresh()->is_approved);
        $this->assertNotNull(Flag::where('post_id', $post->id)->where('type', 'spam')->first());
    }

    #[Test]
    public function the_response_shows_a_held_reply_published_by_its_verdict()
    {
        $this->hold();
        $this->fake([self::HAM]);

        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 3,
            'json' => ['data' => [
                'type' => 'posts',
                'attributes' => ['content' => 'Try the one with disc brakes.'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
            ]],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue(json_decode((string) $response->getBody(), true)['data']['attributes']['isApproved']);
    }

    #[Test]
    public function a_reply_something_else_holds_is_not_sent_when_the_verdict_could_only_hide_it()
    {
        $this->setting('fof-anti-spam.content-filter.held_email_domains', 'machine.local');
        $this->setting('fof-anti-spam.content-filter.auto_flag', false);
        $this->setting('fof-anti-spam.content-filter.ai_score', 50);
        $this->fake([self::SPAM]);

        $post = $this->reply(3);

        SpamCheck::assertNeverPrompted();
        $this->assertNull(PostCheck::where('post_id', $post->id)->value('caught_by'));
    }

    #[Test]
    public function a_post_a_moderator_approved_stays_overturned_when_hidden_later()
    {
        $this->setting('fof-anti-spam.content-filter.ai_score', 50);
        $this->fake([self::SPAM]);
        $post = $this->reply(3);
        $this->assertFalse((bool) $post->is_approved);

        $this->patchPost($post->id, ['isApproved' => true]);
        $this->patchPost($post->id, ['isHidden' => true]);

        $this->assertSame(PostCheck::OUTCOME_OVERTURNED, $this->check($post)->outcome);
    }

    #[Test]
    public function a_verdict_on_text_edited_while_it_was_asked_is_dropped()
    {
        $post = $this->heldPost(Carbon::now());
        $hash = PostJudgement::contentHash($post);
        $this->fake(function () use ($post) {
            $this->database()->table('posts')->where('id', $post->id)->update(['content' => '<t><p>Changed</p></t>']);

            return self::HAM;
        });

        $this->app()->getContainer()->make(PostJudgement::class)->judge($post->id, 0, true, $hash);

        $this->assertFalse((bool) $post->fresh()->is_approved);
        $this->assertSame(PostCheck::VERDICT_PENDING, $this->check($post)->ai_verdict);
    }

    #[Test]
    public function the_verdict_is_added_to_the_flag_the_rules_raised()
    {
        $this->extend((new ContentFilter())->detector(ZebraDetector::class)->spamScoreThreshold(90));
        $this->fake([self::SPAM]);

        $post = $this->reply(3, 'I saw a zebra today.');

        $flags = Flag::where('post_id', $post->id)->where('type', 'spam')->get();
        $this->assertCount(1, $flags);
        $this->assertStringContainsString('Mentions a zebra', $flags[0]->reason_detail);
        $this->assertStringContainsString('Advertises an online casino.', $flags[0]->reason_detail);
    }

    #[Test]
    public function hiding_a_post_after_dismissing_its_flags_confirms_the_catch()
    {
        $this->fake([self::SPAM]);
        $post = $this->reply(3);

        $this->send($this->request('DELETE', "/api/posts/{$post->id}/flags", ['authenticatedAs' => 1]));
        $this->patchPost($post->id, ['isHidden' => true]);

        $this->assertSame(PostCheck::OUTCOME_CONFIRMED, $this->check($post)->outcome);
    }

    #[Test]
    public function an_edit_is_charged_to_the_editor()
    {
        $this->fake([self::HAM]);
        $post = $this->reply(3);

        $this->fake([self::HAM]);
        $cache = $this->app()->getContainer()->make(Cache::class);

        (new JudgePost($post->id, 0, false, PostJudgement::contentHash($post->fresh()), 4))->handle($this->app()->getContainer()->make(PostJudgement::class));

        $this->assertSame(1, (int) $cache->get('fof-anti-spam.ai.calls.4'));
        $this->assertNull($cache->get('fof-anti-spam.ai.calls.3'));
    }

    #[Test]
    public function a_judgement_that_fails_part_way_leaves_nothing_for_its_retry_to_repeat()
    {
        $this->hold();
        $post = $this->heldPost(Carbon::now());
        $this->fake([self::SPAM, self::SPAM]);
        $failed = false;
        $this->app()->getContainer()->make(Dispatcher::class)->listen(PostWasFlaggedAsSpam::class, function () use (&$failed) {
            if (! $failed) {
                $failed = true;

                throw new RuntimeException('The database went away.');
            }
        });
        $judgement = $this->app()->getContainer()->make(PostJudgement::class);

        try {
            $judgement->judge($post->id, 0, true, PostJudgement::contentHash($post));
            $this->fail('The first attempt should have failed.');
        } catch (RuntimeException) {
        }

        $judgement->judge($post->id, 0, true, PostJudgement::contentHash($post));

        $flag = Flag::where('post_id', $post->id)->where('type', 'spam')->sole();
        $this->assertSame(1, substr_count($flag->reason_detail, 'Advertises an online casino.'));
        $this->assertFalse(Flag::where('post_id', $post->id)->where('type', PostJudgement::FLAG_TYPE)->exists());
        $this->assertSame(PostCheck::VERDICT_SPAM, $this->check($post)->ai_verdict);
    }

    private function heldPost(Carbon $since, bool $opening = false): Post
    {
        $this->app();
        $discussionId = 1;

        if ($opening) {
            $discussionId = $this->database()->table('discussions')->insertGetId([
                'title' => 'Choosing tyres', 'slug' => 'choosing-tyres', 'user_id' => 3, 'created_at' => $since, 'comment_count' => 1, 'is_approved' => false, 'is_private' => true,
            ]);
        }

        $id = $this->database()->table('posts')->insertGetId([
            'discussion_id' => $discussionId, 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>Best odds at my casino</p></t>',
            'number' => (int) Post::where('discussion_id', $discussionId)->max('number') + 1, 'created_at' => $since, 'is_approved' => false, 'is_private' => true,
        ]);

        if ($opening) {
            $this->database()->table('discussions')->where('id', $discussionId)->update(['first_post_id' => $id, 'last_post_id' => $id, 'last_post_number' => 1]);
        }

        $post = Post::findOrFail($id);

        Flag::unguarded(fn () => Flag::create(['post_id' => $post->id, 'type' => PostJudgement::FLAG_TYPE, 'created_at' => $since]));

        $check = PostCheck::forPost($post->id, $discussionId);
        $check->created_at = $since;
        $check->held = true;
        $check->ai_verdict = PostCheck::VERDICT_PENDING;
        $check->save();

        return $post;
    }
}
