<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Tests\unit;

use Carbon\Carbon;
use FilesystemIterator;
use Flarum\Foundation\Paths;
use FoF\AntiSpam\Blocklist\BlocklistStore;
use FoF\AntiSpam\Blocklist\LocalSfsLookup;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class BlocklistStoreTest extends TestCase
{
    private const LISTS = [
        'networks' => ['192.0.2.0/24'],
        'domains' => ['exact.test', 'exact.test'],
        'partialDomains' => ['bulk-mail'],
        'usernames' => ["it's literal", 'back\\slash', '$username'],
    ];

    private string $storage;
    private string $path;
    private BlocklistStore $store;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir().'/fof-anti-spam ['.bin2hex(random_bytes(8)).']';
        $this->path = $this->storage.'/fof-anti-spam/blocklists.php';
        $paths = new Paths(['base' => __DIR__, 'public' => __DIR__, 'storage' => $this->storage]);
        $this->store = new BlocklistStore($paths, new Filesystem());
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->storage);
    }

    #[Test]
    public function compiled_lists_preserve_literal_strings_and_index_exact_domains()
    {
        $this->store->replace(self::LISTS);

        $expected = self::LISTS;
        $expected['domains'] = ['exact.test' => true];
        $this->assertSame($expected, $this->store->read());
    }

    #[Test]
    public function the_cache_expires_after_a_day_but_the_lists_remain_usable()
    {
        $now = Carbon::parse('2026-03-28 12:00:00 UTC');
        Carbon::withTestNow($now, fn () => $this->store->replace(self::LISTS));

        [$expiresAt] = include $this->path;
        $this->assertSame($now->timestamp + 86400, $expiresAt);

        Carbon::withTestNow($now->addDays(3), function () {
            $lookup = new LocalSfsLookup($this->store);
            $this->assertTrue($lookup->check('192.0.2.1', null, null)->ip->blacklisted);
            $this->assertTrue($lookup->check(null, 'user@exact.test', null)->email->blacklisted);
        });
    }

    #[Test]
    public function a_reader_picks_up_replacements_after_the_cached_lists_expire()
    {
        Carbon::withTestNow(Carbon::now('UTC')->subDay(), function () {
            $this->store->replace(self::LISTS);
            touch($this->path, Carbon::now()->timestamp);
            $this->assertSame(['exact.test' => true], $this->store->read()['domains']);
        });

        $this->store->replace(['domains' => ['other.test']] + self::LISTS);

        // A worker with the old file cached may use it once while invalidating it.
        $this->assertContains($this->store->read()['domains'], [['exact.test' => true], ['other.test' => true]]);
        $this->assertSame(['other.test' => true], $this->store->read()['domains']);
        $this->assertFileExists($this->path);
        $this->assertCount(1, new FilesystemIterator(dirname($this->path)));
    }

    #[Test]
    public function the_admin_timestamp_tracks_refreshes_without_loading_the_lists()
    {
        $this->assertNull($this->store->updatedAt());
        $this->store->replace(self::LISTS);
        $yesterday = time() - 86400;
        touch($this->path, $yesterday);

        $this->assertSame($yesterday, $this->store->updatedAt()?->getTimestamp());
        $this->store->replace(self::LISTS);
        $this->assertGreaterThan($yesterday, $this->store->updatedAt()?->getTimestamp());
        $this->assertNotContains(realpath($this->path), get_included_files());

        unlink($this->path);
        $this->assertNull($this->store->updatedAt());
    }

    #[Test]
    public function a_directory_at_the_blocklist_path_is_unavailable()
    {
        mkdir($this->path, 0755, true);

        $this->assertNull($this->store->updatedAt());
        $this->assertNull($this->store->read());
    }

    #[Test]
    public function the_check_is_unavailable_without_a_download()
    {
        $lookup = new LocalSfsLookup($this->store);
        $this->assertNull($this->store->read());

        $this->assertFalse($lookup->check('192.0.2.1', null, null)->success);

        $this->store->replace(self::LISTS);
        $this->assertTrue($lookup->check('192.0.2.1', null, null)->success);
        unlink($this->path);
        $this->assertNull($this->store->read());
    }
}
