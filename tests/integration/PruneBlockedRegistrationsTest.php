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
use Flarum\Testing\integration\ConsoleTestCase;
use FoF\AntiSpam\Console\PruneBlockedRegistrationsCommand;
use FoF\AntiSpam\Model\BlockedRegistration;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;

class PruneBlockedRegistrationsTest extends ConsoleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-anti-spam');

        $this->prepareDatabase([
            BlockedRegistration::class => [
                ['id' => 1, 'ip' => '10.0.0.1', 'email' => 'a@spam.test', 'username' => 'a', 'attempted_at' => Carbon::now()->subDays(400)],
                ['id' => 2, 'ip' => '10.0.0.2', 'email' => 'b@spam.test', 'username' => 'b', 'attempted_at' => Carbon::now()->subDays(31)],
                ['id' => 3, 'ip' => '10.0.0.3', 'email' => 'c@spam.test', 'username' => 'c', 'attempted_at' => Carbon::now()->subDays(29)],
                ['id' => 4, 'ip' => '10.0.0.4', 'email' => 'd@spam.test', 'username' => 'd', 'attempted_at' => Carbon::now()],
            ],
        ]);
    }

    /**
     * @return list<int>
     */
    private function remainingIds(): array
    {
        return BlockedRegistration::query()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    #[Test]
    public function nothing_is_deleted_by_default()
    {
        $output = $this->runCommand(['command' => 'fof:anti-spam:prune-blocked-registrations']);

        $this->assertSame([1, 2, 3, 4], $this->remainingIds());
        $this->assertStringContainsString('kept indefinitely', $output);
    }

    #[Test]
    public function records_older_than_the_retention_period_are_deleted()
    {
        $this->setting('fof-anti-spam.blockedRegistrationRetentionDays', 30);

        $output = $this->runCommand(['command' => 'fof:anti-spam:prune-blocked-registrations']);

        $this->assertSame([3, 4], $this->remainingIds());
        $this->assertStringContainsString('Deleted 2 blocked registrations', $output);
    }

    #[Test]
    public function deletion_works_through_more_than_one_batch()
    {
        $this->setting('fof-anti-spam.blockedRegistrationRetentionDays', 30);

        $original = PruneBlockedRegistrationsCommand::$batchSize;
        PruneBlockedRegistrationsCommand::$batchSize = 1;

        try {
            $this->runCommand(['command' => 'fof:anti-spam:prune-blocked-registrations']);
        } finally {
            PruneBlockedRegistrationsCommand::$batchSize = $original;
        }

        $this->assertSame([3, 4], $this->remainingIds());
    }

    #[Test]
    public function a_negative_retention_period_deletes_nothing()
    {
        $this->setting('fof-anti-spam.blockedRegistrationRetentionDays', -5);

        $this->runCommand(['command' => 'fof:anti-spam:prune-blocked-registrations']);

        $this->assertSame([1, 2, 3, 4], $this->remainingIds());
    }

    #[Test]
    public function a_fractional_retention_period_deletes_nothing()
    {
        $this->setting('fof-anti-spam.blockedRegistrationRetentionDays', '30.5');

        $this->runCommand(['command' => 'fof:anti-spam:prune-blocked-registrations']);

        $this->assertSame([1, 2, 3, 4], $this->remainingIds());
    }

    #[Test]
    public function a_retention_period_beyond_the_maximum_deletes_nothing()
    {
        $this->setting('fof-anti-spam.blockedRegistrationRetentionDays', 999999);

        $this->runCommand(['command' => 'fof:anti-spam:prune-blocked-registrations']);

        $this->assertSame([1, 2, 3, 4], $this->remainingIds());
    }

    #[Test]
    public function the_command_is_scheduled_daily()
    {
        $events = collect($this->app()->getContainer()->make(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'fof:anti-spam:prune-blocked-registrations'));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()->expression);
    }
}
