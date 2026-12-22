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
use Flarum\Testing\integration\ConsoleTestCase;
use FoF\AntiSpam\Blocklist\BlocklistStore;
use FoF\AntiSpam\Blocklist\LocalSfsLookup;
use FoF\AntiSpam\SfsMode;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\CommandMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Factory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Filesystem\Filesystem;

class UpdateBlocklistsTest extends ConsoleTestCase
{
    private const COMMAND = 'fof:anti-spam:update-blocklists';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-anti-spam');
    }

    private function fakeDownloads(Response ...$responses): MockHandler
    {
        $handler = new MockHandler($responses);
        $this->app()->getContainer()->instance(Client::class, new Client(['handler' => $handler]));

        return $handler;
    }

    private function fakeValidDownloads(): void
    {
        $this->fakeDownloads(
            $this->list('192.0.2.%d/32'),
            $this->list('domain%d.test'),
            $this->list('partial%d'),
            $this->list('name%d'),
        );
    }

    private function setPublicationTime(Carbon $time): void
    {
        $this->setting(BlocklistStore::REVISION, json_encode([
            'slot' => 1,
            'hash' => hash('sha256', 'lists'),
            'updatedAt' => $time->timestamp,
        ]));
    }

    private function scheduledUpdate(): Event
    {
        $schedule = $this->app()->getContainer()->make(Schedule::class);

        return collect($schedule->events())->sole(fn ($event) => str_contains((string) $event->command, self::COMMAND));
    }

    #[Test]
    #[TestWith(['online'])]
    #[TestWith(['disabled'])]
    public function no_downloads_outside_offline_mode(string $mode)
    {
        $this->setting(SfsMode::SETTING, $mode);
        $this->fakeDownloads();

        $this->assertFalse($this->scheduledUpdate()->filtersPass($this->app()->getContainer()));
        $this->assertStringContainsString('No blocklists downloaded', $this->runCommand(['command' => self::COMMAND]));
    }

    #[Test]
    public function the_first_download_runs_on_the_next_tick_and_retries_after_an_hour()
    {
        $this->setting(SfsMode::SETTING, 'offline');
        $this->fakeDownloads(new Response(503));
        $event = $this->scheduledUpdate();
        $container = $this->app()->getContainer();
        $start = Carbon::now()->startOfMinute();

        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue(Carbon::withTestNow($start, fn () => $event->filtersPass($container)));
        $this->assertStringContainsString('Unexpected response', $this->runCommand(['command' => self::COMMAND, '--if-needed' => true]));
        $this->assertFalse(Carbon::withTestNow($start->copy()->addMinutes(59), fn () => $event->filtersPass($container)));
        $this->assertTrue(Carbon::withTestNow($start->copy()->addHour(), fn () => $event->filtersPass($container)));
    }

    #[Test]
    #[TestWith(['https://example.test', '51 * * * *'])]
    #[TestWith(['https://other.example.test', '56 * * * *'])]
    public function published_lists_are_checked_hourly_at_a_stable_minute_per_forum(string $url, string $expression)
    {
        $this->config('url', $url);
        $this->setting(SfsMode::SETTING, 'offline');
        $this->setPublicationTime(Carbon::now());

        $event = $this->scheduledUpdate();
        $this->assertSame($expression, $event->expression);
        $this->assertStringContainsString('--if-needed', $event->command);
        $this->assertTrue($event->filtersPass($this->app()->getContainer()));
    }

    #[Test]
    public function scheduled_checks_skip_fresh_lists_and_retry_failed_daily_updates()
    {
        $this->setting(SfsMode::SETTING, 'offline');
        $published = Carbon::now('UTC')->startOfMinute()->addSeconds(10);
        $this->setPublicationTime($published);
        $http = $this->fakeDownloads(new Response(503), new Response(503));
        $disk = $this->app()->getContainer()->make(Factory::class)->disk(BlocklistStore::DISK);
        $check = fn () => $this->runCommand(['command' => self::COMMAND, '--if-needed' => true]);

        try {
            $disk->put('lists-1.json', 'lists');
            $nextDay = $published->copy()->addDay()->startOfMinute();
            $this->assertStringContainsString('up to date', Carbon::withTestNow($nextDay->copy()->subHour(), $check));
            $this->assertCount(2, $http);
            $this->assertStringContainsString('Unexpected response', Carbon::withTestNow($nextDay, $check));
            $this->assertStringContainsString('Unexpected response', Carbon::withTestNow($nextDay->copy()->addHour(), $check));
            $this->assertSame('lists', $disk->get('lists-1.json'));
        } finally {
            (new Filesystem())->remove($this->tmpDir().'/storage/fof-anti-spam');
        }
    }

    #[Test]
    public function a_missing_publication_is_restored_even_when_the_local_cache_is_current()
    {
        $this->setting(SfsMode::SETTING, 'offline');
        $this->fakeValidDownloads();
        $container = $this->app()->getContainer();
        $store = $container->make(BlocklistStore::class);
        $disk = $container->make(Factory::class)->disk(BlocklistStore::DISK);
        $directory = $this->tmpDir().'/storage/fof-anti-spam';

        try {
            $store->replace(['networks' => [], 'domains' => ['old.test'], 'partialDomains' => [], 'usernames' => []]);
            $this->assertNotNull($store->read());
            $disk->delete('lists-1.json');

            $this->assertStringContainsString('updated', $this->runCommand(['command' => self::COMMAND, '--if-needed' => true]));
            $this->assertTrue($disk->exists('lists-0.json'));
            $this->assertArrayHasKey('domain1.test', $store->read()['domains']);
            $this->assertStringContainsString('up to date', $this->runCommand(['command' => self::COMMAND, '--if-needed' => true]));
        } finally {
            (new Filesystem())->remove([$directory, $directory.'-cache']);
        }
    }

    #[Test]
    public function a_concurrent_update_skips_downloads_even_without_the_isolated_option()
    {
        $this->setting(SfsMode::SETTING, 'offline');
        $http = $this->fakeDownloads(new Response(503));
        $mutex = $this->app()->getContainer()->make(CommandMutex::class);
        $command = $this->console()->find(self::COMMAND);

        $this->assertTrue($mutex->create($command));

        try {
            $this->assertStringContainsString('already running', $this->runCommand(['command' => self::COMMAND]));
            $this->assertCount(1, $http);
            $this->assertFalse($mutex->create($command));
        } finally {
            $mutex->forget($command);
        }

        $this->assertStringContainsString('Unexpected response', $this->runCommand(['command' => self::COMMAND]));
        $this->assertCount(0, $http);
    }

    #[Test]
    public function publication_respects_a_revision_written_by_another_process_after_boot()
    {
        $this->setting(SfsMode::SETTING, 'offline');
        $this->fakeValidDownloads();
        $container = $this->app()->getContainer();
        $disk = $container->make(Factory::class)->disk(BlocklistStore::DISK);
        $database = $container->make(DatabaseSettingsRepository::class);
        $this->assertNull($container->make(BlocklistStore::class)->publishedAt());

        try {
            $disk->put('lists-1.json', 'previous');
            $database->set(BlocklistStore::REVISION, json_encode([
                'slot' => 1,
                'hash' => hash('sha256', 'previous'),
                'updatedAt' => Carbon::now()->timestamp,
            ]));

            $this->assertStringContainsString('updated', $this->runCommand(['command' => self::COMMAND]));
            $this->assertSame('previous', $disk->get('lists-1.json'));
            $this->assertSame(0, json_decode($database->get(BlocklistStore::REVISION), true)['slot']);
        } finally {
            (new Filesystem())->remove($this->tmpDir().'/storage/fof-anti-spam');
        }
    }

    private function list(string $entry): Response
    {
        $lines = array_map(fn (int $i) => sprintf($entry, $i), range(1, 10));

        return new Response(200, ['Content-Type' => 'text/plain'], "# comment\r\n".implode("\r\n", $lines));
    }

    #[Test]
    public function downloads_request_plain_text_without_automatic_decompression()
    {
        $this->setting(SfsMode::SETTING, 'offline');
        $http = $this->fakeDownloads(new Response(200, [
            'Content-Type' => 'text/plain',
            'Content-Encoding' => 'gzip',
        ], 'compressed data'));

        $this->assertStringContainsString('Unexpected response', $this->runCommand(['command' => self::COMMAND]));
        $this->assertSame('identity', $http->getLastRequest()->getHeaderLine('Accept-Encoding'));
        $this->assertFalse($http->getLastOptions()['decode_content']);
    }

    #[Test]
    public function oversized_or_repetitive_downloads_do_not_replace_the_lists()
    {
        $this->setting(SfsMode::SETTING, 'offline');
        $this->fakeDownloads(
            new Response(200, ['Content-Type' => 'text/plain'], str_repeat('x', 8 * 1024 * 1024 + 1)),
            new Response(200, ['Content-Type' => 'text/plain'], str_repeat("192.0.2.0/24\n", 20_001)),
            $this->list('192.0.2.0/24'),
        );

        $store = $this->app()->getContainer()->make(BlocklistStore::class);
        foreach (['Blocklist exceeds', 'Too many lines', 'Too few entries'] as $error) {
            $this->assertStringContainsString($error, $this->runCommand(['command' => self::COMMAND]));
            $this->assertNull($store->updatedAt());
        }
    }

    #[Test]
    public function the_four_lists_are_replaced_together_and_matched_locally()
    {
        $this->setting(SfsMode::SETTING, 'offline');
        $http = $this->fakeDownloads(
            $this->list("192.0.2.0/24\n2001:db8::/32\n198.51.100.%d/32"),
            $this->list("Exact.test\nexact.test\ndomain%d.test"),
            $this->list("Bulk-Mail\nbulk-mail\npartial%d"),
            $this->list("Spammer\nFÖÖ\nname%d"),
            $this->list('203.0.113.%d/32'),
            new Response(200, ['Content-Type' => 'text/html'], '<html>Error</html>'),
            $this->list('192.0.2.0/33'),
            $this->list('0.0.0.0/0'),
        );

        $container = $this->app()->getContainer();
        $lookup = $container->make(LocalSfsLookup::class);
        $store = $container->make(BlocklistStore::class);

        $directory = $this->tmpDir().'/storage/fof-anti-spam';

        try {
            $this->assertStringContainsString('updated', $this->runCommand(['command' => self::COMMAND]));
            $disk = $container->make(Factory::class)->disk(BlocklistStore::DISK);
            $this->assertSame(['lists-1.json'], $disk->files());
            $this->assertSame('private', $disk->getVisibility('lists-1.json'));
            $this->assertFileDoesNotExist($directory.'-cache/blocklists.php');
            $this->assertNotNull($store->publishedAt());
            $this->assertEquals($store->publishedAt(), $store->updatedAt());
            $this->assertSame('GET', $http->getLastRequest()->getMethod());
            $this->assertSame('https://www.stopforumspam.com/downloads/toxic_usernames_partial.txt', (string) $http->getLastRequest()->getUri());

            $result = $lookup->check('192.0.2.1', 'a@EXACT.test', 'aSpamMer123');
            $this->assertTrue($result->ip->blacklisted);
            $this->assertTrue($result->email->blacklisted);
            $this->assertTrue($result->username->blacklisted);
            $this->assertTrue($lookup->check('2001:db8::1', null, null)->ip->blacklisted);
            $this->assertTrue($lookup->check(null, 'a@site.BULK-mail.test', null)->email->blacklisted);
            $this->assertTrue($lookup->check(null, null, 'prefixFöö')->username->blacklisted);
            $this->assertTrue($lookup->check(null, '"a@b"@exact.test', null)->email->blacklisted);
            $this->assertNull($lookup->check(null, 'exact.test', null)->email);
            $this->assertNull($lookup->check(null, 'bulk-mail@sub.exact.test', null)->email);

            $original = $store->read();
            $this->assertCount(11, $original['domains']);
            $this->assertCount(11, $original['partialDomains']);

            foreach (['Unexpected response', 'Invalid entry', 'Invalid entry'] as $error) {
                $this->assertStringContainsString($error, $this->runCommand(['command' => self::COMMAND]));
                $this->assertSame($original, $store->read());
            }
        } finally {
            (new Filesystem())->remove([$directory, $directory.'-cache']);
        }
    }
}
