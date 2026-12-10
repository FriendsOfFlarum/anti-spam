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
use Flarum\Discussion\Discussion;
use Flarum\Flags\Flag;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\AntiSpam\ContentFilter\ConfigurationManager;
use FoF\AntiSpam\Extend\ContentFilter;
use FoF\AntiSpam\Model\PostCheck;
use PHPUnit\Framework\Attributes\Test;

class HeldBeforeTest extends TestCase
{
    private const REASON = 'An earlier post from this account was held as spam';

    protected function setup(): void
    {
        parent::setup();

        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'new_user', 'email' => 'new@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()],
                ['id' => 4, 'username' => 'old_user', 'email' => 'old@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()->subYear(), 'comment_count' => 100],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Welcome', 'created_at' => Carbon::now()->subYear(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'is_approved' => 1],
                ['id' => 2, 'title' => 'Bank help', 'created_at' => Carbon::now()->subHour(), 'user_id' => 1, 'first_post_id' => 2, 'comment_count' => 1, 'is_approved' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Welcome</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subYear(), 'is_approved' => 1],
                ['id' => 2, 'discussion_id' => 2, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Help?</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subHour(), 'is_approved' => 1],
                // The established member's first post, so they are past the age limit too.
                ['id' => 3, 'discussion_id' => 1, 'user_id' => 4, 'type' => 'comment', 'content' => '<t><p>Hello all</p></t>', 'number' => 2, 'created_at' => Carbon::now()->subYear(), 'is_approved' => 1],
                // And about once a month since, so they are not coming back after a silence either.
                ...array_map(fn (int $month) => [
                    'id' => 20 + $month, 'discussion_id' => 1, 'user_id' => 4, 'type' => 'comment', 'content' => "<t><p>Monthly reply $month</p></t>",
                    'number' => 50 + $month, 'created_at' => Carbon::now()->subMonths($month), 'is_approved' => 1,
                ], range(1, 11)),
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $check
     * @param array<string, mixed> $post
     */
    private function caughtEarlier(int $userId, bool $approved = false, array $check = [], array $post = []): void
    {
        $this->prepareDatabase([
            Post::class => [
                ['id' => 10, 'discussion_id' => 2, 'user_id' => $userId, 'type' => 'comment', 'content' => '<t><p>Call our helpline +62 815 9933 929</p></t>', 'number' => 2, 'created_at' => Carbon::now()->subMinutes(5), 'is_approved' => $approved ? 1 : 0, ...$post],
            ],
            PostCheck::class => [
                ['id' => 1, 'post_id' => 10, 'discussion_id' => 2, 'user_id' => $userId, 'rules_score' => 50, 'caught_by' => PostCheck::CAUGHT_BY_RULES, 'caught_at' => Carbon::now()->subMinutes(5), 'created_at' => Carbon::now()->subMinutes(5), ...$check],
            ],
        ]);
    }

    private function reply(int $userId, string $content = 'Thanks, that sorted it out for me.'): Post
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => $userId,
                'json' => ['data' => [
                    'type' => 'posts',
                    'attributes' => ['content' => $content],
                    'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
                ]],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        return Post::where('user_id', $userId)->orderBy('id', 'desc')->firstOrFail();
    }

    private function spamFlag(Post $post): ?Flag
    {
        return Flag::where('post_id', $post->id)->where('type', 'spam')->first();
    }

    #[Test]
    public function the_next_post_is_held_while_an_earlier_one_waits()
    {
        $this->caughtEarlier(3);

        $post = $this->reply(3);

        $this->assertFalse((bool) $post->is_approved);
        $this->assertStringContainsString(self::REASON, $this->spamFlag($post)->reason_detail);
    }

    #[Test]
    public function an_earlier_post_its_author_hid_still_counts()
    {
        $this->caughtEarlier(3, post: ['hidden_at' => Carbon::now(), 'hidden_user_id' => 3]);

        $this->assertFalse((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function an_earlier_post_a_moderator_removed_counts()
    {
        $this->caughtEarlier(3, check: ['outcome' => PostCheck::OUTCOME_CONFIRMED], post: ['hidden_at' => Carbon::now(), 'hidden_user_id' => 1]);

        $this->assertFalse((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function approving_the_held_post_releases_the_account()
    {
        $this->caughtEarlier(3);

        $response = $this->send(
            $this->request('PATCH', '/api/posts/10', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'posts', 'id' => '10', 'attributes' => ['isApproved' => true]]],
            ])
        );
        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(PostCheck::OUTCOME_OVERTURNED, PostCheck::where('post_id', 10)->value('outcome'));

        $post = $this->reply(3);

        $this->assertTrue((bool) $post->is_approved);
        $this->assertNull($this->spamFlag($post));
    }

    #[Test]
    public function a_catch_overturned_after_an_older_one_releases_the_account()
    {
        $this->caughtEarlier(3, approved: true, check: ['outcome' => PostCheck::OUTCOME_OVERTURNED]);
        $this->prepareDatabase([
            Post::class => [
                ['id' => 9, 'discussion_id' => 2, 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>Older</p></t>', 'number' => 3, 'created_at' => Carbon::now()->subMinutes(9), 'is_approved' => 0],
            ],
            PostCheck::class => [
                ['id' => 2, 'post_id' => 9, 'discussion_id' => 2, 'user_id' => 3, 'rules_score' => 50, 'caught_by' => PostCheck::CAUGHT_BY_RULES, 'caught_at' => Carbon::now()->subMinutes(9), 'created_at' => Carbon::now()->subMinutes(9)],
            ],
        ]);

        $this->assertTrue((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function a_post_that_was_only_flagged_does_not_count()
    {
        $this->caughtEarlier(3, approved: true, check: ['rules_score' => 35]);

        $post = $this->reply(3);

        $this->assertTrue((bool) $post->is_approved);
        $this->assertNull($this->spamFlag($post));
    }

    #[Test]
    public function a_post_only_members_reported_does_not_count()
    {
        $this->caughtEarlier(3, check: ['caught_by' => PostCheck::CAUGHT_BY_MEMBERS]);

        $this->assertTrue((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function established_members_are_left_alone()
    {
        $this->caughtEarlier(4);

        $this->assertTrue((bool) $this->reply(4)->is_approved);
    }

    #[Test]
    public function it_can_be_turned_off()
    {
        $this->setting('fof-anti-spam.content-filter.hold_after_catch', false);
        $this->caughtEarlier(3);

        $this->assertTrue((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function it_can_be_turned_off_in_code()
    {
        $this->extend((new ContentFilter())->holdPostsAfterCatch(false));
        $this->caughtEarlier(3);

        $this->assertTrue((bool) $this->reply(3)->is_approved);

        $config = $this->app()->getContainer()->make(ConfigurationManager::class);
        $this->assertTrue($config->toArray()['holdAfterCatch']['isCodeConfigured']);
    }

    #[Test]
    public function an_earlier_post_a_moderator_deleted_counts()
    {
        $this->prepareDatabase([
            PostCheck::class => [
                ['post_id' => 99, 'discussion_id' => 2, 'user_id' => 3, 'rules_score' => 50, 'caught_by' => PostCheck::CAUGHT_BY_RULES, 'caught_at' => Carbon::now(), 'created_at' => Carbon::now(), 'outcome' => PostCheck::OUTCOME_CONFIRMED],
            ],
        ]);

        $this->assertFalse((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function a_post_still_waiting_for_the_ai_does_not_count()
    {
        $this->caughtEarlier(3, check: ['held' => true]);

        $this->assertTrue((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function an_ai_catch_counts_only_once_a_moderator_confirms_it()
    {
        $this->caughtEarlier(3, check: ['caught_by' => PostCheck::CAUGHT_BY_AI]);

        $this->assertTrue((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function a_confirmed_ai_catch_counts()
    {
        $this->caughtEarlier(3, check: ['caught_by' => PostCheck::CAUGHT_BY_AI, 'outcome' => PostCheck::OUTCOME_CONFIRMED]);

        $this->assertFalse((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function it_holds_at_a_raised_spam_threshold()
    {
        $this->setting('fof-anti-spam.content-filter.spam_threshold', 70);
        $this->caughtEarlier(3, check: ['rules_score' => 70]);

        $this->assertFalse((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function it_holds_at_a_spam_threshold_of_0()
    {
        $this->setting('fof-anti-spam.content-filter.spam_threshold', 0);
        $this->caughtEarlier(3);

        $this->assertFalse((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function a_post_held_only_for_following_one_is_a_follow_up()
    {
        $this->caughtEarlier(3);

        $post = $this->reply(3);

        $this->assertFalse((bool) $post->is_approved);
        $this->assertSame(PostCheck::CAUGHT_BY_FOLLOW_UP, PostCheck::where('post_id', $post->id)->value('caught_by'));
    }

    #[Test]
    public function a_follow_up_with_evidence_of_its_own_is_a_rules_catch()
    {
        $this->setting('fof-anti-spam.content-filter.spam_threshold', 80);
        $this->setting('fof-anti-spam.content-filter.flag_threshold', 50);
        $this->setting('fof-anti-spam.content-filter.detect_local_phones', true);
        $this->caughtEarlier(3, check: ['rules_score' => 80]);

        $post = $this->reply(3, 'Call our helpline +62 815 9933 929, or +62 815 9933 930');

        $this->assertFalse((bool) $post->is_approved);
        $this->assertSame(PostCheck::CAUGHT_BY_RULES, PostCheck::where('post_id', $post->id)->value('caught_by'));
    }

    #[Test]
    public function approving_a_follow_up_releases_the_account()
    {
        $this->caughtEarlier(3);
        $followUp = $this->reply(3);

        $response = $this->send(
            $this->request('PATCH', "/api/posts/$followUp->id", [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'posts', 'id' => (string) $followUp->id, 'attributes' => ['isApproved' => true]]],
            ])
        );
        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        // Past core's flood limit.
        Post::whereKey($followUp->id)->update(['created_at' => Carbon::now()->subMinute()]);

        $this->assertTrue((bool) $this->reply(3, 'Thanks again, all working now.')->is_approved);
    }

    #[Test]
    public function dismissing_a_flag_on_a_published_post_does_not_release_a_held_one()
    {
        $this->caughtEarlier(3);
        $this->prepareDatabase([
            Post::class => [
                ['id' => 11, 'discussion_id' => 2, 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>Flagged</p></t>', 'number' => 4, 'created_at' => Carbon::now()->subMinutes(2), 'is_approved' => 1],
            ],
            PostCheck::class => [
                ['post_id' => 11, 'discussion_id' => 2, 'user_id' => 3, 'rules_score' => 35, 'caught_by' => PostCheck::CAUGHT_BY_RULES, 'caught_at' => Carbon::now()->subMinutes(2), 'created_at' => Carbon::now()->subMinutes(2), 'outcome' => PostCheck::OUTCOME_OVERTURNED],
            ],
        ]);

        $this->assertFalse((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function deleting_the_held_discussion_confirms_it()
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 3, 'title' => 'Bank helpline', 'created_at' => Carbon::now()->subMinutes(5), 'user_id' => 3, 'first_post_id' => 12, 'comment_count' => 1, 'is_approved' => 0, 'is_private' => 1],
            ],
            Post::class => [
                ['id' => 12, 'discussion_id' => 3, 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>Call us</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subMinutes(5), 'is_approved' => 0, 'is_private' => 1],
            ],
            PostCheck::class => [
                ['post_id' => 12, 'discussion_id' => 3, 'user_id' => 3, 'rules_score' => 0, 'caught_by' => PostCheck::CAUGHT_BY_AI, 'caught_at' => Carbon::now()->subMinutes(5), 'created_at' => Carbon::now()->subMinutes(5)],
            ],
        ]);

        $response = $this->send($this->request('DELETE', '/api/discussions/3', ['authenticatedAs' => 1]));
        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());

        $this->assertSame(PostCheck::OUTCOME_CONFIRMED, PostCheck::where('post_id', 12)->value('outcome'));
        $this->assertFalse((bool) $this->reply(3)->is_approved);
    }

    #[Test]
    public function deleting_the_account_forgets_its_catches()
    {
        $this->caughtEarlier(3);

        $response = $this->send($this->request('DELETE', '/api/users/3', ['authenticatedAs' => 1]));
        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());

        $this->assertNull(PostCheck::findOrFail(1)->user_id);
    }

    #[Test]
    public function a_sure_ai_verdict_overturned_releases_the_account()
    {
        $this->caughtEarlier(3);
        $this->prepareDatabase([
            PostCheck::class => [
                ['post_id' => 98, 'discussion_id' => 2, 'user_id' => 3, 'rules_score' => 0, 'caught_by' => PostCheck::CAUGHT_BY_AI, 'caught_at' => Carbon::now(), 'created_at' => Carbon::now(), 'outcome' => PostCheck::OUTCOME_OVERTURNED],
            ],
        ]);

        $this->assertTrue((bool) $this->reply(3)->is_approved);
    }
}
