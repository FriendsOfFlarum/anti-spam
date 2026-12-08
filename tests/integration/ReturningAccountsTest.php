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
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Command\ConfirmEmail;
use Flarum\User\EmailToken;
use Flarum\User\PasswordToken;
use Flarum\User\User;
use Illuminate\Contracts\Bus\Dispatcher;
use PHPUnit\Framework\Attributes\Test;

/**
 * An established account that starts again: that is how a stolen account starts posting, so the
 * window applies again from there.
 */
class ReturningAccountsTest extends TestCase
{
    private const string SPAM = 'Hubungi layanan WhatsApp di +91 98765 43210 sekarang';

    private int $nextPostId = 100;

    protected function setup(): void
    {
        parent::setup();

        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'member', 'email' => 'member@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()->subYears(8), 'comment_count' => 40],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Help thread', 'created_at' => Carbon::now()->subYears(8), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'is_approved' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>What is wrong?</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subYears(8), 'is_approved' => 1],
            ],
        ]);
    }

    private function postedAt(Carbon ...$times): void
    {
        $this->prepareDatabase([
            Post::class => array_map(function (Carbon $time) {
                $id = $this->nextPostId++;

                return [
                    'id' => $id, 'discussion_id' => 1, 'user_id' => 3, 'type' => 'comment',
                    'content' => "<t><p>Reply number $id</p></t>", 'number' => $id,
                    'created_at' => $time, 'is_approved' => 1,
                ];
            }, $times),
        ]);
    }

    /**
     * Posting about once a month for the last year: past both limits, with no long silence.
     */
    private function postedRegularly(): void
    {
        $this->postedAt(Carbon::now()->subYears(8), ...array_map(fn (int $months) => Carbon::now()->subMonths($months), range(12, 1)));
    }

    private function passwordChangedAt(Carbon $time): void
    {
        $this->app();

        User::query()->whereKey(3)->update(['password_changed_at' => $time]);
    }

    private function emailChangedAt(Carbon $time): void
    {
        $this->app();

        User::query()->whereKey(3)->update(['email_changed_at' => $time]);
    }

    private function reply(string $content = self::SPAM): Post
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
    public function a_member_posting_after_years_of_silence_is_monitored_by_default()
    {
        $this->postedAt(Carbon::now()->subYears(8));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_member_who_posts_regularly_is_not_monitored()
    {
        $this->postedRegularly();

        $this->assertTrue((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function the_posts_after_coming_back_count_as_a_new_members_first_ones()
    {
        // The posts made since coming back, not the one making it, are what is counted.
        $this->postedAt(Carbon::now()->subYears(8), ...array_map(fn (int $days) => Carbon::now()->subDays($days), [5, 5, 4, 4, 3]));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function the_hours_after_coming_back_count_as_a_new_members_first_ones()
    {
        // More posts than the count, but all within the first day back.
        $this->postedAt(Carbon::now()->subYears(8), ...array_map(fn (int $hours) => Carbon::now()->subHours($hours), [20, 18, 16, 14, 12, 10, 8]));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_member_past_both_limits_since_coming_back_is_no_longer_monitored()
    {
        $this->postedAt(Carbon::now()->subYears(8), ...array_map(fn (int $days) => Carbon::now()->subDays($days), [9, 8, 7, 6, 5, 4]));

        $this->assertTrue((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_shorter_silence_than_the_setting_is_not_a_return()
    {
        $this->setting('fof-anti-spam.content-filter.monitor_dormant_days', 365);
        // Monthly for two years, then quiet for 210 days.
        $this->postedAt(...array_map(fn (int $days) => Carbon::now()->subDays($days), range(930, 210, 30)));

        $this->assertTrue((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function the_default_is_half_a_year()
    {
        $this->postedAt(...array_map(fn (int $days) => Carbon::now()->subDays($days), range(930, 210, 30)));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_silence_shorter_than_the_hours_is_found_between_posts_inside_them()
    {
        $this->setting('fof-anti-spam.content-filter.monitor_dormant_days', 1);
        $this->setting('fof-anti-spam.content-filter.monitor_hours_old', 72);
        $this->postedRegularly();
        $this->postedAt(...array_map(fn (int $hours) => Carbon::now()->subHours($hours), [73, 70, 69, 68, 67, 66, 65, 20, 19, 18, 17, 16, 15]));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function zero_days_turns_it_off()
    {
        $this->setting('fof-anti-spam.content-filter.monitor_dormant_days', 0);
        $this->postedAt(Carbon::now()->subYears(8));

        $this->assertTrue((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function an_ordinary_post_after_coming_back_is_published()
    {
        $this->postedAt(Carbon::now()->subYears(8));

        $this->assertTrue((bool) $this->reply('Back after a long time. Has the upgrade guide changed?')->is_approved);
    }

    #[Test]
    public function a_member_who_changed_their_email_address_today_is_monitored()
    {
        $this->postedRegularly();
        $this->emailChangedAt(Carbon::now()->subHours(2));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_member_who_changed_their_email_address_long_ago_is_not_monitored()
    {
        $this->postedAt(Carbon::now()->subYears(8), ...array_map(fn (int $days) => Carbon::now()->subDays($days), [60, 50, 40, 30, 20, 10]));
        $this->emailChangedAt(Carbon::now()->subDays(70));

        $this->assertTrue((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function the_posts_after_an_email_change_count_as_a_new_members_first_ones()
    {
        $this->postedRegularly();
        $this->postedAt(...array_map(fn (int $hours) => Carbon::now()->subHours($hours), [60, 58, 56, 54, 52]));
        $this->emailChangedAt(Carbon::now()->subDays(3));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function the_hours_after_an_email_change_run_from_the_first_post_after_it()
    {
        // Waiting before posting gains an account nothing, as for a new member.
        $this->postedRegularly();
        $this->postedAt(...array_map(fn (int $minutes) => Carbon::now()->subMinutes($minutes), [60, 50, 40, 30, 20, 10]));
        $this->emailChangedAt(Carbon::now()->subDays(3));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_silence_restarts_the_post_count_with_no_hours()
    {
        $this->setting('fof-anti-spam.content-filter.monitor_hours_old', 0);
        $this->postedAt(Carbon::now()->subYears(8));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_blank_setting_keeps_the_default_rather_than_turning_it_off()
    {
        // An emptied number field in the admin panel saves an empty string.
        $this->setting('fof-anti-spam.content-filter.monitor_dormant_days', '');
        $this->postedAt(Carbon::now()->subYears(8));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function an_email_change_confirmed_by_the_member_is_recorded()
    {
        $this->app();
        $token = EmailToken::generate('someone-else@machine.local', 3);
        $token->save();

        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new ConfirmEmail($token->token));

        $this->assertNotNull(User::findOrFail(3)->email_changed_at);
    }

    #[Test]
    public function an_email_change_is_recorded()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/users/3', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'users', 'id' => '3', 'attributes' => ['email' => 'someone-else@machine.local']]],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $changedAt = User::findOrFail(3)->email_changed_at;
        $this->assertNotNull($changedAt);
        $this->assertLessThan(60, Carbon::parse($changedAt)->diffInSeconds(Carbon::now(), true));
    }

    #[Test]
    public function a_password_change_does_not_restart_the_window_by_default()
    {
        $this->postedRegularly();
        $this->passwordChangedAt(Carbon::now()->subHours(2));

        $this->assertTrue((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_password_change_restarts_the_window_when_turned_on()
    {
        // A thief who resets the password through the owner's mailbox keeps the address.
        $this->setting('fof-anti-spam.content-filter.monitor_after_password_change', true);
        $this->postedRegularly();
        $this->passwordChangedAt(Carbon::now()->subHours(2));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function the_posts_after_a_password_change_count_as_a_new_members_first_ones()
    {
        $this->setting('fof-anti-spam.content-filter.monitor_after_password_change', true);
        $this->postedRegularly();
        $this->postedAt(...array_map(fn (int $hours) => Carbon::now()->subHours($hours), [60, 58, 56, 54, 52]));
        $this->passwordChangedAt(Carbon::now()->subDays(3));

        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_password_change_long_ago_does_not_restart_the_window()
    {
        $this->setting('fof-anti-spam.content-filter.monitor_after_password_change', true);
        $this->postedAt(Carbon::now()->subYears(8), ...array_map(fn (int $days) => Carbon::now()->subDays($days), [60, 50, 40, 30, 20, 10]));
        $this->passwordChangedAt(Carbon::now()->subDays(70));

        $this->assertTrue((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_password_reset_through_the_mailbox_holds_the_next_post_when_turned_on()
    {
        $this->setting('fof-anti-spam.content-filter.monitor_after_password_change', true);
        $this->postedRegularly();
        $this->app();
        $token = PasswordToken::generate(3);
        $token->save();

        $response = $this->send($this->requestWithCsrfToken(
            $this->request('POST', '/reset')->withParsedBody([
                'passwordToken' => $token->token,
                'password' => 'a-new-password',
                'password_confirmation' => 'a-new-password',
            ])
        ));

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertNotNull(User::findOrFail(3)->password_changed_at);
        $this->assertSame('member@machine.local', User::findOrFail(3)->email);
        $this->assertFalse((bool) $this->reply()->is_approved);
    }

    #[Test]
    public function a_password_change_is_recorded()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/users/3', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'users', 'id' => '3', 'attributes' => ['password' => 'a-new-password']]],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $changedAt = User::findOrFail(3)->password_changed_at;
        $this->assertNotNull($changedAt);
        $this->assertLessThan(60, Carbon::parse($changedAt)->diffInSeconds(Carbon::now(), true));
    }
}
