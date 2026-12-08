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
use Flarum\Group\Group;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * Marking someone as a spammer must not let anyone delete what they could not delete through core.
 */
class SpamblockPermissionsTest extends TestCase
{
    protected function allowedRepeatedQueries(): array
    {
        // The block acts on each post and discussion through its model, so the per-record
        // statements repeat by design (see SpamblockTest).
        return [
            'posts` set `hidden_at` = ?, `hidden_user_id` = ? where `id` = ?',
            'posts" set "hidden_at" = ?, "hidden_user_id" = ? where "id" = ?',
            'posts` where `id` = ?',
            'posts" where "id" = ?',
            '`.`post_id` = ? and',
            '"."post_id" = ? and',
            'notifications` where ? = ? and `subject_id` = ?',
            'notifications" where ? = ? and "subject_id" = ?',
            'users` set `comment_count` = ? where `id` = ?',
            'users" set "comment_count" = ? where "id" = ?',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'a_moderator', 'email' => 'a_mod@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'toby', 'email' => 'toby@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'bad_user', 'email' => 'bad_user@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'user.spamblock'],
            ],
            Discussion::class => [
                ['id' => 2, 'title' => 'Spam 1', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 5, 'first_post_id' => 4, 'comment_count' => 2, 'last_post_id' => 5, 'last_post_number' => 2],
                ['id' => 3, 'title' => 'Spam 2', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 5, 'first_post_id' => 6, 'comment_count' => 1, 'last_post_id' => 6, 'last_post_number' => 1],
                ['id' => 4, 'title' => 'Normal', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 4, 'first_post_id' => 7, 'comment_count' => 2, 'last_post_id' => 8, 'last_post_number' => 2],
            ],
            Post::class => [
                ['id' => 4, 'number' => 1, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 5, 'type' => 'comment', 'content' => '<r>Spam</r>'],
                // Someone else's reply in the spammer's discussion: deleting the discussion takes it too.
                ['id' => 5, 'number' => 2, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 4, 'type' => 'comment', 'content' => '<r>Innocent reply</r>'],
                ['id' => 6, 'number' => 1, 'discussion_id' => 3, 'created_at' => Carbon::now(), 'user_id' => 5, 'type' => 'comment', 'content' => '<r>More spam</r>'],
                ['id' => 7, 'number' => 1, 'discussion_id' => 4, 'created_at' => Carbon::now(), 'user_id' => 4, 'type' => 'comment', 'content' => '<r>Normal</r>'],
                ['id' => 8, 'number' => 2, 'discussion_id' => 4, 'created_at' => Carbon::now(), 'user_id' => 5, 'type' => 'comment', 'content' => '<r>Spam reply</r>'],
            ],
        ]);
    }

    protected function grantModerators(string ...$permissions): void
    {
        $this->prepareDatabase([
            'group_permission' => array_map(
                fn (string $permission) => ['group_id' => Group::MODERATOR_ID, 'permission' => $permission],
                $permissions
            ),
        ]);
    }

    protected function tagTheDiscussions(): void
    {
        $this->extension('flarum-tags');

        $this->prepareDatabase([
            'tags' => [
                ['id' => 1, 'name' => 'Restricted', 'slug' => 'restricted', 'position' => 0, 'is_restricted' => true],
                ['id' => 2, 'name' => 'Open', 'slug' => 'open', 'position' => 1, 'is_restricted' => false],
            ],
            'discussion_tag' => [
                ['discussion_id' => 2, 'tag_id' => 1],
                ['discussion_id' => 3, 'tag_id' => 2],
                ['discussion_id' => 4, 'tag_id' => 2],
            ],
        ]);
    }

    protected function spamblock(array $options = [], int $as = 3)
    {
        return $this->send(
            $this->request('POST', 'api/users/5/spamblock', [
                'authenticatedAs' => $as,
                'json' => $options ? ['options' => $options] : [],
            ])
        );
    }

    protected function assertNothingWasDone(): void
    {
        $this->assertNotNull(User::find(5));

        foreach ([2, 3] as $id) {
            $this->assertNull(Discussion::find($id)->hidden_at, "Discussion $id must be left alone");
        }

        foreach ([4, 6, 8] as $id) {
            $this->assertNull(CommentPost::find($id)->hidden_at, "Post $id must be left alone");
        }
    }

    protected function forumPermissions(int $as = 3): array
    {
        $response = $this->send($this->request('GET', 'api', ['authenticatedAs' => $as]));

        return json_decode((string) $response->getBody(), true)['data']['attributes']['fof-anti-spam']['can'];
    }

    #[Test]
    public function asking_to_delete_the_account_without_user_delete_is_refused()
    {
        $response = $this->spamblock(['deleteUser' => true]);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertNothingWasDone();
    }

    #[Test]
    public function asking_to_delete_discussions_without_discussion_delete_is_refused()
    {
        $response = $this->spamblock(['deleteDiscussions' => true]);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertNothingWasDone();
    }

    #[Test]
    public function asking_to_delete_posts_without_delete_posts_is_refused()
    {
        $response = $this->spamblock(['deletePosts' => true]);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertNothingWasDone();
    }

    #[Test]
    public function admin_defaults_to_delete_fall_back_to_hiding_for_a_moderator_without_the_permissions()
    {
        $this->setting('fof-anti-spam.actions.deleteUser', true);
        $this->setting('fof-anti-spam.actions.deleteDiscussions', true);
        $this->setting('fof-anti-spam.actions.deletePosts', true);

        $response = $this->spamblock();

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull(User::find(5), 'The account must not be deleted');

        foreach ([2, 3] as $id) {
            $this->assertNotNull(Discussion::find($id)?->hidden_at, "Discussion $id must be hidden, not deleted");
        }

        foreach ([4, 6, 8] as $id) {
            $this->assertNotNull(CommentPost::find($id)?->hidden_at, "Post $id must be hidden, not deleted");
        }

        $this->assertNotNull(CommentPost::find(5), 'Another member\'s reply must survive');
    }

    #[Test]
    public function admin_defaults_to_delete_apply_to_a_moderator_with_the_permissions()
    {
        $this->grantModerators('user.delete', 'discussion.delete', 'discussion.deletePosts');
        $this->setting('fof-anti-spam.actions.deleteUser', true);
        $this->setting('fof-anti-spam.actions.deleteDiscussions', true);
        $this->setting('fof-anti-spam.actions.deletePosts', true);

        $response = $this->spamblock();

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(User::find(5));
        $this->assertNull(Discussion::find(2));
        $this->assertNull(Discussion::find(3));
        $this->assertNull(CommentPost::find(8));
    }

    #[Test]
    public function a_moderator_can_still_choose_to_hide_when_the_admin_default_is_to_delete()
    {
        $this->grantModerators('user.delete', 'discussion.delete', 'discussion.deletePosts');
        $this->setting('fof-anti-spam.actions.deleteUser', true);
        $this->setting('fof-anti-spam.actions.deleteDiscussions', true);
        $this->setting('fof-anti-spam.actions.deletePosts', true);

        $response = $this->spamblock(['deleteUser' => false, 'deleteDiscussions' => false, 'deletePosts' => false]);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertNotNull(User::find(5));
        $this->assertNotNull(Discussion::find(2)->hidden_at);
        $this->assertNotNull(CommentPost::find(8)->hidden_at);
    }

    #[Test]
    public function each_delete_option_needs_only_its_own_permission()
    {
        $this->grantModerators('discussion.deletePosts');

        $response = $this->spamblock(['deletePosts' => true]);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull(User::find(5));
        $this->assertNotNull(Discussion::find(2)->hidden_at, 'Discussions are hidden: deleting them was not asked for');
        $this->assertNull(CommentPost::find(8), 'The reply in someone else\'s discussion is deleted');
    }

    #[Test]
    public function an_admin_can_delete_everything()
    {
        $response = $this->spamblock(['deleteUser' => true, 'deleteDiscussions' => true, 'deletePosts' => true], 1);

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(User::find(5));
        $this->assertNull(Discussion::find(2));
        $this->assertNull(CommentPost::find(8));
    }

    #[Test]
    public function discussions_in_a_restricted_tag_the_moderator_cannot_delete_in_are_hidden_instead()
    {
        $this->tagTheDiscussions();
        // Visible, so it is the tag's delete permission that is missing.
        $this->grantModerators('tag1.viewForum', 'discussion.delete', 'discussion.deletePosts');

        $response = $this->spamblock(['deleteDiscussions' => true, 'deletePosts' => true]);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $this->assertNotNull(Discussion::find(2), 'The discussion in the restricted tag is kept');
        $this->assertNotNull(Discussion::find(2)->hidden_at, 'and hidden');
        $this->assertNotNull(CommentPost::find(4), 'Its posts are kept');
        $this->assertNotNull(CommentPost::find(4)->hidden_at, 'and hidden');
        $this->assertNotNull(CommentPost::find(5), 'Another member\'s reply in it survives');

        $this->assertNull(Discussion::find(3), 'The discussion in the open tag is deleted');
        $this->assertNull(CommentPost::find(8), 'The reply in the open tag is deleted');
    }

    #[Test]
    public function a_permission_given_only_in_a_tag_allows_deleting_there()
    {
        $this->tagTheDiscussions();
        $this->grantModerators('tag1.viewForum', 'tag1.discussion.delete', 'tag1.discussion.deletePosts');

        $response = $this->spamblock(['deleteDiscussions' => true, 'deletePosts' => true]);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(Discussion::find(2), 'The discussion in the tag the permission was given in is deleted');
        $this->assertNotNull(Discussion::find(3)->hidden_at, 'The other is hidden');
        $this->assertNotNull(CommentPost::find(8)->hidden_at, 'The reply outside the tag is hidden');
    }

    #[Test]
    public function content_the_moderator_cannot_see_is_hidden_rather_than_deleted()
    {
        // Core's delete endpoints answer 404 for what the actor can't see, whatever the permission.
        $this->tagTheDiscussions();
        $this->grantModerators('tag1.discussion.delete', 'tag1.discussion.deletePosts');

        $response = $this->spamblock(['deleteDiscussions' => true, 'deletePosts' => true]);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull(Discussion::find(2)?->hidden_at);
        $this->assertNotNull(CommentPost::find(4)?->hidden_at);
    }

    #[Test]
    public function posts_are_judged_by_the_tags_their_discussion_had_before_the_quarantine_move()
    {
        $this->tagTheDiscussions();
        $this->grantModerators('tag1.viewForum', 'discussion.deletePosts');
        $this->setting('fof-anti-spam.actions.moveDiscussionsToTags', '[3]');
        $this->prepareDatabase([
            'tags' => [['id' => 3, 'name' => 'Quarantine', 'slug' => 'quarantine', 'position' => 2, 'is_restricted' => false]],
        ]);

        $response = $this->spamblock(['deletePosts' => true, 'moveDiscussionsToQuarantine' => true]);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull(CommentPost::find(4)?->hidden_at, 'Restricted tag 1 gives no deletePosts, so the post is hidden');
        $this->assertNull(CommentPost::find(6), 'Open tag 2 falls back to the global deletePosts');
        $this->assertEquals(
            [3],
            $this->database()->table('discussion_tag')->where('discussion_id', 2)->pluck('tag_id')->map(fn ($id) => (int) $id)->all(),
            'The surviving discussion is still moved'
        );
    }

    #[Test]
    public function posts_are_deleted_even_when_hiding_their_discussion_takes_it_out_of_sight()
    {
        // Moderators are seeded with discussion.hide, which keeps hidden discussions in sight.
        $this->prepareDatabase([
            Group::class => [['id' => 5, 'name_singular' => 'Cleaner', 'name_plural' => 'Cleaners']],
            User::class => [['id' => 6, 'username' => 'cleaner', 'email' => 'cleaner@machine.local', 'is_email_confirmed' => 1]],
            'group_user' => [['user_id' => 6, 'group_id' => 5]],
            'group_permission' => [
                ['group_id' => 5, 'permission' => 'user.spamblock'],
                ['group_id' => 5, 'permission' => 'discussion.deletePosts'],
            ],
        ]);

        $response = $this->spamblock(['deletePosts' => true], 6);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(CommentPost::find(4), 'The post in the spammer\'s discussion is deleted');
        $this->assertNotNull(Discussion::find(2)?->hidden_at, 'Its discussion, with another member\'s reply, is hidden');
        $this->assertNull(CommentPost::find(8));
    }

    #[Test]
    public function deleting_discussions_that_share_a_tag_keeps_the_tag_count_right()
    {
        $this->extension('flarum-tags');
        $this->grantModerators('discussion.delete');
        $this->prepareDatabase([
            'tags' => [
                ['id' => 2, 'name' => 'Open', 'slug' => 'open', 'position' => 0, 'discussion_count' => 3],
            ],
            'discussion_tag' => [
                ['discussion_id' => 2, 'tag_id' => 2],
                ['discussion_id' => 3, 'tag_id' => 2],
                ['discussion_id' => 4, 'tag_id' => 2],
            ],
        ]);

        $response = $this->spamblock(['deleteDiscussions' => true]);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(Discussion::find(2));
        $this->assertNull(Discussion::find(3));
        $this->assertSame(1, (int) $this->database()->table('tags')->where('id', 2)->value('discussion_count'));
    }

    #[Test]
    public function the_forum_tells_a_moderator_without_delete_permissions_they_cannot_delete()
    {
        $this->assertSame(['deleteDiscussions' => false, 'deletePosts' => false], $this->forumPermissions());
    }

    #[Test]
    public function the_forum_tells_a_moderator_with_delete_permissions_they_can_delete()
    {
        $this->grantModerators('discussion.delete', 'discussion.deletePosts');

        $this->assertSame(['deleteDiscussions' => true, 'deletePosts' => true], $this->forumPermissions());
    }

    #[Test]
    public function the_forum_counts_a_delete_permission_given_only_in_a_tag()
    {
        $this->tagTheDiscussions();
        $this->grantModerators('tag1.discussion.delete');

        $this->assertSame(['deleteDiscussions' => true, 'deletePosts' => false], $this->forumPermissions());
    }

    #[Test]
    public function the_forum_tells_an_admin_they_can_delete()
    {
        $this->assertSame(['deleteDiscussions' => true, 'deletePosts' => true], $this->forumPermissions(1));
    }
}
