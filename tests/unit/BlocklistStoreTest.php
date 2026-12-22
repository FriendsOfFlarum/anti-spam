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
use Flarum\Settings\DatabaseSettingsRepository;
use Flarum\Settings\MemoryCacheSettingsRepository;
use FoF\AntiSpam\Blocklist\BlocklistStore;
use FoF\AntiSpam\Blocklist\LocalSfsLookup;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Filesystem\Filesystem as LocalFiles;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOException;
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
    private FilesystemAdapter $disk;
    private SQLiteConnection $database;
    private MemoryCacheSettingsRepository $settings;
    private BlocklistStore $store;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir().'/fof-anti-spam ['.bin2hex(random_bytes(8)).']';
        $this->path = $this->storage.'/web/fof-anti-spam-cache/blocklists.php';
        $adapter = new InMemoryFilesystemAdapter();
        $this->disk = new FilesystemAdapter(new Flysystem($adapter), $adapter);
        $this->database = new SQLiteConnection($this->settingsDatabase());
        $this->settings = new MemoryCacheSettingsRepository(new DatabaseSettingsRepository($this->database));
        $this->store = $this->storeFor('web');
    }

    private function settingsDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');

        return $pdo;
    }

    private function storeFor(string $node, ?FilesystemAdapter $disk = null, ?Filesystem $files = null): BlocklistStore
    {
        $paths = new Paths(['base' => __DIR__, 'public' => __DIR__, 'storage' => $this->storage.'/'.$node]);
        $disks = $this->createStub(Factory::class);
        $disks->method('disk')->willReturn($disk ?? $this->disk);
        $cache = new FileStore(new LocalFiles(), $paths->storage.'/cache');

        return new BlocklistStore($paths, $files ?? new Filesystem(), $disks, $this->settings, $this->database, $cache, new NullLogger());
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
    public function stale_lists_remain_usable_and_cached_until_replaced()
    {
        Carbon::withTestNow(Carbon::now()->subDays(3), fn () => $this->store->replace(self::LISTS));
        $this->store->read();
        include $this->path;
        $cached = function_exists('opcache_is_script_cached') && opcache_is_script_cached($this->path);

        $lookup = new LocalSfsLookup($this->store);
        $this->assertTrue($lookup->check('192.0.2.1', null, null)->ip->blacklisted);
        $this->assertTrue($lookup->check(null, 'user@exact.test', null)->email->blacklisted);
        if ($cached) {
            $this->assertTrue(opcache_is_script_cached($this->path));
        }
    }

    #[Test]
    public function a_reader_picks_up_replacements_even_without_opcache_timestamp_checks()
    {
        $this->store->replace(self::LISTS);
        $this->store->read();
        $this->assertSame(['exact.test' => true], $this->store->read()['domains']);

        $this->store->replace(['domains' => ['other.test']] + self::LISTS);

        $this->assertSame(['other.test' => true], $this->store->read()['domains']);
        $this->disk->delete($this->disk->files());
        $this->assertSame(['other.test' => true], $this->store->read()['domains']);
        $this->assertFileExists($this->path);
        $this->assertCount(1, new FilesystemIterator(dirname($this->path)));
    }

    #[Test]
    public function nodes_build_their_own_cache_from_the_latest_publication()
    {
        $this->assertNull($this->store->updatedAt());
        $publisher = $this->storeFor('scheduler');
        Carbon::withTestNow(Carbon::yesterday(), fn () => $publisher->replace(self::LISTS));
        $this->assertFileDoesNotExist($this->path);
        $this->assertEquals(Carbon::yesterday(), $this->store->updatedAt());
        $this->assertFileExists($this->path);

        $publisher->replace(self::LISTS);
        $publisher->replace(self::LISTS);
        $this->assertCount(2, $this->disk->files());
        $this->assertSame($this->store->read(), $this->storeFor('another-web')->read());

        $this->disk->delete($this->disk->files());
        $this->assertEquals($publisher->publishedAt(), $this->store->updatedAt());
        $this->assertSame(['exact.test' => true], $this->store->read()['domains']);
    }

    #[Test]
    public function identical_downloads_keep_their_latest_timestamp_during_an_outage()
    {
        Carbon::withTestNow(Carbon::now()->subWeek(), fn () => $this->store->replace(self::LISTS));
        $original = $this->store->read();

        Carbon::withTestNow(Carbon::yesterday(), fn () => $this->store->replace(self::LISTS));
        $lastUpdate = $this->store->publishedAt();
        $this->assertEquals($lastUpdate, $this->store->updatedAt());

        $this->store->replace(['domains' => ['other.test']] + self::LISTS);
        $this->disk->delete($this->disk->files());

        $this->assertSame($original, $this->store->read());
        $this->assertEquals($lastUpdate, $this->store->updatedAt());
    }

    #[Test]
    public function a_lagging_replica_does_not_trigger_a_download_or_overwrite_the_active_file()
    {
        $this->store->replace(self::LISTS);
        $original = $this->disk->get('lists-1.json');
        $this->database->setReadPdo($this->settingsDatabase());

        $this->assertFalse($this->store->needsUpdate());
        $this->store->replace(['domains' => ['other.test']] + self::LISTS);

        $this->assertSame($original, $this->disk->get('lists-1.json'));
        $this->assertTrue($this->disk->exists('lists-0.json'));
    }

    #[Test]
    public function a_partial_upload_keeps_the_previous_publication_available_to_new_servers()
    {
        $this->store->replace(self::LISTS);
        $disk = $this->createStub(FilesystemAdapter::class);
        $disk->method('put')->willReturnCallback(function (string $path, string $json) {
            $this->disk->put($path, substr($json, 0, 10));

            return false;
        });

        try {
            $this->storeFor('scheduler', $disk)->replace(['domains' => ['other.test']] + self::LISTS);
            $this->fail('Expected publication to fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Could not write', $e->getMessage());
        }

        $this->assertSame(['exact.test' => true], $this->storeFor('fresh')->read()['domains']);
    }

    #[Test]
    public function a_failed_cache_write_still_allows_the_current_registration_to_be_checked()
    {
        $this->store->replace(self::LISTS);
        $files = $this->createStub(Filesystem::class);
        $files->method('dumpFile')->willThrowException(new IOException('Read-only cache'));
        $web = $this->storeFor('web', files: $files);

        $result = (new LocalSfsLookup($web))->check(null, 'user@exact.test', null);

        $this->assertTrue($result->success);
        $this->assertTrue($result->email->blacklisted);
        $this->assertFileDoesNotExist($this->path);
    }

    #[Test]
    public function only_the_server_falling_back_to_cached_lists_waits_a_minute_to_retry()
    {
        Carbon::withTestNow(Carbon::yesterday(), fn () => $this->store->replace(self::LISTS));
        $original = $this->store->read();
        $other = $this->storeFor('other-web');
        $this->assertSame($original, $other->read());
        $this->store->replace(['domains' => ['other.test']] + self::LISTS);
        $published = $this->disk->get('lists-0.json');
        $this->disk->put('lists-0.json', '{}');

        $now = Carbon::now();
        $this->assertSame($original, Carbon::withTestNow($now, $this->store->read(...)));
        $this->assertEquals(Carbon::yesterday(), $this->store->updatedAt());
        $this->assertNull($this->storeFor('fresh')->read());

        $this->disk->put('lists-0.json', $published);
        $this->assertSame(['other.test' => true], $other->read()['domains']);
        $this->assertSame(['other.test' => true], $this->storeFor('fresh')->read()['domains']);

        $web = $this->storeFor('web');
        $this->assertSame($original, Carbon::withTestNow($now->copy()->addSeconds(59), $web->read(...)));
        $recovered = Carbon::withTestNow($now->copy()->addMinute(), $web->read(...));
        $this->assertSame(['other.test' => true], $recovered['domains']);
    }

    #[Test]
    public function a_new_publication_bypasses_the_cooldown_even_if_the_contents_are_identical()
    {
        $this->store->replace(self::LISTS);
        $original = $this->store->read();
        $new = ['domains' => ['other.test']] + self::LISTS;
        $this->store->replace($new);

        $disk = $this->createMock(FilesystemAdapter::class);
        $disk->expects($this->once())->method('get')->willThrowException(new RuntimeException('Offline'));
        $this->assertSame($original, $this->storeFor('web', $disk)->read());
        $this->assertSame($original, $this->storeFor('web', $disk)->read());

        $this->store->replace($new);
        $this->assertSame(['other.test' => true], $this->store->read()['domains']);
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
        $this->assertTrue($lookup->check('192.0.2.1', null, null)->success);
        $this->assertFileExists($this->path);
    }
}
