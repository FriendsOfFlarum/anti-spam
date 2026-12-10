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
use Flarum\Tags\Tag;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\AntiSpam\Ai\SpamCheck;
use FoF\AntiSpam\ContentFilter\Detectors\AiDetector;
use Illuminate\Contracts\Cache\Repository as Cache;
use PHPUnit\Framework\Attributes\Test;

class AiTagCountTest extends TestCase
{
    use InteractsWithAi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'flarum-tags', 'flarum-ai', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'new_user', 'email' => 'new@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'Bikes', 'slug' => 'bikes', 'position' => 0, 'discussion_count' => 0],
            ],
        ]);

        // On the first run after test setup, flarum/tags' default settings migration isn't visible yet.
        $this->setting('flarum-tags.min_primary_tags', 1);
        $this->setting('flarum-tags.max_primary_tags', 1);
        $this->setting('flarum-tags.min_secondary_tags', 0);
        $this->setting('flarum-tags.max_secondary_tags', 3);
        $this->setting('fof-anti-spam.content-filter.ai_score', 50);
        $this->aiConnection();
        $this->enableAiFeature(AiDetector::FEATURE);
    }

    #[Test]
    public function a_discussion_the_verdict_hides_after_it_started_is_no_longer_counted_in_its_tags()
    {
        // Published first, so its tags count it until the verdict hides it.
        $this->setting('fof-anti-spam.content-filter.ai_hold', false);
        $this->app()->getContainer()->make(Cache::class)->flush();
        SpamCheck::fake([['spam' => true, 'confidence' => 92, 'reason' => 'Advertises an online casino.']]);

        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 3,
            'json' => ['data' => [
                'type' => 'discussions',
                'attributes' => ['title' => 'Huge casino bonus', 'content' => 'Free spins for new players.'],
                'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]],
            ]],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $tag = Tag::findOrFail(1);
        $this->assertSame(0, (int) $tag->discussion_count);
        $this->assertNull($tag->last_posted_discussion_id);
    }
}
