<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\AntiSpam\Model\BlockedRegistration;
use FoF\AntiSpam\Model\PostCheck;
use PHPUnit\Framework\Attributes\Test;

/**
 * The statistics endpoint behind the dashboard widget.
 *
 * Served by this extension rather than through flarum/statistics, whose entity list is a
 * hardcoded private array that rejects any model it does not already know.
 */
class BlockedRegistrationStatsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => true],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['permission' => 'fof-anti-spam.viewBlockedRegistrations', 'group_id' => Group::MODERATOR_ID],
            ],
            BlockedRegistration::class => [
                [
                    'id' => 1, 'ip' => '10.0.0.1', 'email' => 'a@spam.example', 'username' => 'a',
                    'provider' => 'flarum', 'attempted_at' => Carbon::now()->subDays(3),
                    'reasons' => '{"reasons":["blacklisted"],"context":{}}',
                ],
                [
                    'id' => 2, 'ip' => '10.0.0.2', 'email' => 'b@spam.example', 'username' => 'b',
                    'provider' => 'flarum', 'attempted_at' => Carbon::now()->subDays(2),
                    'reasons' => '{"reasons":["blacklisted","frequency"],"context":{}}',
                ],
                [
                    'id' => 3, 'ip' => '10.0.0.3', 'email' => 'c@spam.example', 'username' => 'c',
                    'provider' => 'github', 'attempted_at' => Carbon::now()->subDay(),
                    'reasons' => null,
                ],
            ],
        ]);
    }

    private function stats(array $params = [], int $as = 1): array
    {
        $response = $this->send(
            $this->request('GET', '/api/fof/anti-spam/statistics', ['authenticatedAs' => $as])
                ->withQueryParams($params)
        );

        $this->assertEquals(200, $response->getStatusCode());

        return json_decode($response->getBody()->getContents(), true);
    }

    #[Test]
    public function a_guest_cannot_read_statistics()
    {
        $response = $this->send($this->request('GET', '/api/fof/anti-spam/statistics'));

        // assertAdmin() denies rather than challenges, so a guest gets 403 like any other
        // non-admin. Either way the data is not served.
        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function a_non_admin_cannot_read_statistics()
    {
        // Being able to view the blocked list is not the same as reading forum-wide statistics,
        // which live on the admin dashboard.
        $response = $this->send(
            $this->request('GET', '/api/fof/anti-spam/statistics', ['authenticatedAs' => 3])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function lifetime_statistics_report_registrations_blocked()
    {
        $blocked = $this->stats(['period' => 'lifetime'])['registrationsBlocked'];

        $this->assertSame(3, $blocked['total']);

        // The period figures are what make the total mean anything; all three rows were
        // seeded within the last week.
        $this->assertSame(3, $blocked['period']);
        $this->assertSame(0, $blocked['previousPeriod']);
    }

    #[Test]
    public function spamblocks_are_reported_when_flarum_audit_is_enabled()
    {
        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam', 'flarum-audit');
        $this->app();

        // Spamblocks are not stored by this extension; flarum/audit is what records them,
        // which is why the metric is conditional on it.
        $this->assertArrayHasKey('usersMarkedAsSpammers', $this->stats(['period' => 'lifetime']));
    }

    #[Test]
    public function spamblocks_are_omitted_when_flarum_audit_is_absent()
    {
        // Without audit there is nowhere to read them from, so the widget must not show a
        // figure at all rather than showing a misleading zero.
        $this->assertArrayNotHasKey('usersMarkedAsSpammers', $this->stats(['period' => 'lifetime']));
    }

    #[Test]
    public function flagged_posts_are_read_from_the_audit_log_not_the_flags_table()
    {
        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam', 'flarum-audit');
        $this->app();

        // flarum/flags deletes a flag row when it is dismissed and when its post is deleted,
        // so a count from that table would fall as moderators work. The durable record is the
        // audit action this extension registers itself.
        $this->assertArrayHasKey('postsFlagged', $this->stats(['period' => 'lifetime']));
    }

    #[Test]
    public function flagged_posts_are_omitted_without_flarum_audit()
    {
        $this->assertArrayNotHasKey('postsFlagged', $this->stats(['period' => 'lifetime']));
    }

    #[Test]
    public function open_spam_flags_are_reported_separately_and_always()
    {
        // The queue is answerable from the flags table whether or not audit is installed, and
        // is the one question that table can answer honestly.
        $this->assertArrayHasKey('flagsAwaitingReview', $this->stats(['period' => 'lifetime']));
    }

    #[Test]
    public function lifetime_statistics_count_each_rule_that_fired()
    {
        $byReason = $this->stats(['period' => 'lifetime'])['byReason'];

        // Row 2 tripped two rules, so it counts once against each.
        $this->assertSame(2, $byReason['blacklisted']);
        $this->assertSame(1, $byReason['frequency']);
    }

    #[Test]
    public function rows_without_recorded_reasons_are_counted_separately()
    {
        $byReason = $this->stats(['period' => 'lifetime'])['byReason'];

        // Row 3 predates the reasons column. Attributing it to a rule would be a guess, so it
        // is reported as what it is: unexplained.
        $this->assertSame(1, $byReason['unrecorded']);
    }

    #[Test]
    public function lifetime_statistics_break_down_by_provider()
    {
        $byProvider = $this->stats(['period' => 'lifetime'])['byProvider'];

        $this->assertSame(2, $byProvider['flarum']);
        $this->assertSame(1, $byProvider['github']);
    }

    #[Test]
    public function timed_statistics_are_keyed_by_timestamp()
    {
        $timed = $this->stats();

        $this->assertNotEmpty($timed);
        $this->assertSame(3, array_sum($timed));

        foreach (array_keys($timed) as $key) {
            $this->assertTrue(ctype_digit((string) $key), 'Buckets should be keyed by unix timestamp');
        }
    }

    #[Test]
    public function posts_caught_are_counted_by_what_caught_them()
    {
        $now = Carbon::now();
        $row = fn (int $id, ?string $by, ?string $verdict, ?string $outcome, Carbon $at) => [
            'id' => $id, 'post_id' => $id, 'discussion_id' => 1, 'caught_by' => $by, 'ai_verdict' => $verdict,
            'outcome' => $outcome, 'caught_at' => $by ? $at : null, 'created_at' => $at,
            'judged_at' => in_array($verdict, [PostCheck::VERDICT_SPAM, PostCheck::VERDICT_CLEAN], true) ? $at : null,
        ];

        $this->prepareDatabase([
            PostCheck::class => [
                $row(1, PostCheck::CAUGHT_BY_RULES, null, null, $now->copy()->subDay()),
                $row(2, PostCheck::CAUGHT_BY_RULES, null, PostCheck::OUTCOME_OVERTURNED, $now->copy()->subDays(2)),
                $row(3, PostCheck::CAUGHT_BY_RULES, null, null, $now->copy()->subDays(10)),
                $row(4, PostCheck::CAUGHT_BY_AI, PostCheck::VERDICT_SPAM, PostCheck::OUTCOME_CONFIRMED, $now->copy()->subDay()),
                $row(5, PostCheck::CAUGHT_BY_AI, PostCheck::VERDICT_SPAM, PostCheck::OUTCOME_OVERTURNED, $now->copy()->subDays(20)),
                $row(6, PostCheck::CAUGHT_BY_MEMBERS, PostCheck::VERDICT_CLEAN, null, $now->copy()->subDay()),
                $row(7, null, PostCheck::VERDICT_CLEAN, null, $now->copy()->subDay()),
                $row(8, PostCheck::CAUGHT_BY_AI, PostCheck::VERDICT_SPAM, null, $now->copy()->subDays(40)),
            ],
        ]);

        $stats = $this->stats(['period' => 'lifetime']);

        $this->assertSame(['period' => 2, 'previousPeriod' => 1, 'overturned' => 1], $stats['postsCaught']['rules']);
        $this->assertSame(['period' => 1, 'previousPeriod' => 0, 'overturned' => 0], $stats['postsCaught']['ai']);
        $this->assertSame(['period' => 1, 'previousPeriod' => 0, 'overturned' => 0, 'aiJudgedClean' => 1], $stats['postsCaught']['members']);
        $this->assertArrayNotHasKey('aiLast30Days', $stats);
        $this->assertSame(['judged' => 4, 'caught' => 2, 'confirmed' => 1, 'overturned' => 1, 'missed' => 1], $this->stats(['period' => 'ai'])['aiLast30Days']);
    }
}
