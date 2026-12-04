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
use FoF\AntiSpam\Extend\ContentFilter;
use FoF\AntiSpam\Tests\fixtures\ZebraDetector;
use PHPUnit\Framework\Attributes\Test;

class CustomDetectorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'new_user', 'email' => 'new@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Welcome', 'created_at' => Carbon::now()->subYear(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'is_approved' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Welcome</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subYear(), 'is_approved' => 1],
            ],
        ]);
    }

    private function reply(string $content): Post
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 3,
                'json' => ['data' => [
                    'type' => 'posts',
                    'attributes' => ['content' => $content],
                    'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
                ]],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        return Post::where('user_id', 3)->orderBy('id', 'desc')->firstOrFail();
    }

    #[Test]
    public function a_detector_added_by_the_extender_is_run()
    {
        $this->extend((new ContentFilter())->detector(ZebraDetector::class));

        $post = $this->reply('I saw a zebra today.');

        $this->assertFalse((bool) $post->is_approved);
        $this->assertStringContainsString('[Zebra Detector] Mentions a zebra', Flag::where('post_id', $post->id)->where('type', 'spam')->firstOrFail()->reason_detail);
    }

    #[Test]
    public function the_built_in_detectors_still_run_beside_it()
    {
        $this->extend((new ContentFilter())->detector(ZebraDetector::class));

        $post = $this->reply('Call me on +44 20 7946 0958');

        $this->assertNotNull(Flag::where('post_id', $post->id)->where('type', 'spam')->first());
    }

    #[Test]
    public function adding_a_detector_keeps_configuration_set_in_code_elsewhere()
    {
        $this->extend((new ContentFilter())->blockPhoneNumbers(false));
        $this->extend((new ContentFilter())->detector(ZebraDetector::class));

        $this->assertTrue((bool) $this->reply('Call me on +44 20 7946 0958')->is_approved);
    }

    #[Test]
    public function it_can_be_disabled_like_a_built_in_one()
    {
        $this->extend((new ContentFilter())->detector(ZebraDetector::class)->disableDetector(ZebraDetector::class));

        $this->assertTrue((bool) $this->reply('I saw a zebra today.')->is_approved);
    }
}
