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
use Flarum\Settings\DatabaseSettingsRepository;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\AntiSpam\Api\SfsClient;
use FoF\AntiSpam\Job\ReportSpammerJob;
use FoF\AntiSpam\SfsMode;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Reporting a spammer used to scrape the address off their first post, so an account caught before
 * it posted anything could never be reported — exactly the accounts worth reporting soonest.
 */
class ReportWithoutPostsTest extends TestCase
{
    use FakesStopForumSpam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStopForumSpam();

        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                [
                    'id' => 5, 'username' => 'never_posted', 'email' => 'never@machine.local',
                    'is_email_confirmed' => 1, 'joined_at' => Carbon::now(), 'registration_ip' => '203.0.113.9',
                ],
            ],
        ]);
    }

    private function spamblock(int $id): int
    {
        return $this->send(
            $this->request('POST', '/api/users/'.$id.'/spamblock', [
                'authenticatedAs' => 1,
                'json' => ['options' => ['reportToSfs' => true]],
            ])
        )->getStatusCode();
    }

    #[Test]
    public function a_spammer_who_never_posted_can_still_be_reported()
    {
        $this->app()->getContainer()->make('flarum.settings')->set(SfsClient::KEY, 'a-real-key');

        $this->assertEquals(200, $this->spamblock(5));

        $reports = $this->sfsReports();

        $this->assertCount(1, $reports, 'The account should have been reported using its registration address');
        $this->assertEquals('203.0.113.9', $reports[0]['ip_addr']);
        $this->assertEquals('never_posted', $reports[0]['username']);
    }

    #[Test]
    #[TestWith(['offline'])]
    #[TestWith(['disabled'])]
    #[TestWith(['invalid'])]
    public function even_an_explicit_report_requires_online_mode(string $mode)
    {
        $this->setting(SfsMode::SETTING, $mode);
        $this->setting(SfsClient::KEY, 'a-real-key');

        $response = $this->send($this->request('GET', '/api', ['authenticatedAs' => 1]));
        $options = json_decode((string) $response->getBody(), true)['data']['attributes']['fof-anti-spam'];
        $this->assertFalse($options['stopforumspam']['canReport']);
        $this->assertFalse($options['stopforumspam']['enabled']);
        $this->assertFalse($options['default-options']['reportToSfs']);

        $this->assertSame(200, $this->spamblock(5));
        $this->assertSame([], $this->sfsReports());
        $this->assertFalse($this->app()->getContainer()->resolved(SfsClient::class));
    }

    #[Test]
    #[TestWith([SfsMode::SETTING, 'offline'])]
    #[TestWith([SfsMode::SETTING, 'disabled'])]
    #[TestWith([SfsMode::SETTING, 'invalid'])]
    #[TestWith([SfsClient::KEY, ''])]
    public function a_queued_report_rechecks_permission_even_if_the_worker_cached_online_settings(string $key, string $value)
    {
        $this->setting(SfsClient::KEY, 'a-real-key');
        $container = $this->app()->getContainer();
        $job = new ReportSpammerJob('never_posted', 'never@machine.local', '203.0.113.9');

        $this->assertSame('online', $container->make('flarum.settings')->get(SfsMode::SETTING));
        $container->make(DatabaseSettingsRepository::class)->set($key, $value);
        $container->call([$job, 'handle']);

        $this->assertSame([], $this->sfsReports());
    }

    #[Test]
    public function nothing_is_reported_without_an_api_key()
    {
        $this->assertEquals(200, $this->spamblock(5));

        $this->assertCount(0, $this->sfsReports(), 'Submissions need a key; lookups never did');
    }

    #[Test]
    public function an_account_with_no_address_at_all_is_not_reported()
    {
        $this->app();

        $settings = $this->app()->getContainer()->make('flarum.settings');
        $settings->set(SfsClient::KEY, 'a-real-key');

        User::find(5)->forceFill(['registration_ip' => null])->save();

        $this->assertEquals(200, $this->spamblock(5));

        // Never invent an address: reporting the wrong one gets an innocent party listed.
        $this->assertCount(0, $this->sfsReports());
    }
}
