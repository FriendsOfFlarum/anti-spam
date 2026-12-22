<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Blocklist;

use Carbon\Carbon;
use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Container\Attributes\Give;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\ConnectionInterface;
use League\Flysystem\Visibility;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @phpstan-type Lists array{networks: list<string>, domains: array<string, true>, partialDomains: list<string>, usernames: list<string>}
 * @phpstan-type Revision array{slot: int, hash: string, updatedAt: int}
 * @phpstan-type Snapshot array{hash: string, updatedAt: int, lists: Lists}
 */
class BlocklistStore
{
    public const DISK = 'fof-anti-spam-blocklists';
    public const REVISION = 'fof-anti-spam.blocklistRevision';

    private const FAILED_REVISION = 'fof-anti-spam.failed-blocklist-revision';
    private const RETRY_SECONDS = 60;

    private string $path;

    public function __construct(
        Paths $paths,
        private Filesystem $files,
        private Factory $disks,
        private SettingsRepositoryInterface $settings,
        private ConnectionInterface $database,
        #[Give('cache.filestore')] private Store $localCache,
        private LoggerInterface $log
    ) {
        $this->path = $paths->storage.'/fof-anti-spam-cache/blocklists.php';
    }

    /**
     * Publish all four lists together. Callers must validate and lowercase the entries first.
     *
     * @param array{networks: list<string>, domains: list<string>, partialDomains: list<string>, usernames: list<string>} $lists
     */
    public function replace(array $lists): void
    {
        // Write to the inactive slot so a failed upload leaves the current lists intact.
        $slot = 1 - ($this->revision(fromPrimary: true)['slot'] ?? 0);
        $json = json_encode($lists, JSON_THROW_ON_ERROR);
        if (! $this->disks->disk(self::DISK)->put("lists-$slot.json", $json, Visibility::PRIVATE)) {
            throw new RuntimeException('Could not write StopForumSpam blocklists.');
        }

        $this->settings->set(self::REVISION, json_encode([
            'slot' => $slot,
            'hash' => hash('sha256', $json),
            'updatedAt' => Carbon::now()->timestamp,
        ], JSON_THROW_ON_ERROR));
    }

    /** Return the last publication time without contacting shared storage at startup. */
    public function publishedAt(): ?Carbon
    {
        $revision = $this->revision();

        return $revision ? Carbon::createFromTimestampUTC($revision['updatedAt']) : null;
    }

    /** Check the shared publication under the update lock, independently of this server's PHP cache. */
    public function needsUpdate(): bool
    {
        $revision = $this->revision(fromPrimary: true);

        // Compare by scheduler minute so download time does not push the next update back an hour.
        return $revision === null
            || $revision['updatedAt'] <= Carbon::now('UTC')->subDay()->endOfMinute()->timestamp
            || ! $this->disks->disk(self::DISK)->exists("lists-{$revision['slot']}.json");
    }

    /** Show admins the age of the lists this web server can actually use. */
    public function updatedAt(): ?Carbon
    {
        $snapshot = $this->snapshot();

        return $snapshot ? Carbon::createFromTimestampUTC($snapshot['updatedAt']) : null;
    }

    /** @return Lists|null The last usable lists, or null before the first successful load. */
    public function read(): ?array
    {
        return $this->snapshot()['lists'] ?? null;
    }

    /** @return Revision|null */
    private function revision(bool $fromPrimary = false): ?array
    {
        // Under the update lock, both cached settings and replicas can predate the last publication.
        $value = $fromPrimary
            ? $this->database->table('settings')->useWritePdo()->where('key', self::REVISION)->value('value')
            : $this->settings->get(self::REVISION);

        $revision = json_decode((string) $value, true);
        if (! in_array($revision['slot'] ?? null, [0, 1], true)
            || ! is_string($revision['hash'] ?? null)
            || ! is_int($revision['updatedAt'] ?? null)) {
            return null;
        }

        return $revision;
    }

    /** @return Snapshot|null */
    private function snapshot(): ?array
    {
        $revision = $this->revision();
        if (! $revision) {
            return null;
        }

        $cached = is_file($this->path) && is_readable($this->path) ? include $this->path : null;
        $sameLists = $cached && $cached['hash'] === $revision['hash'];
        if ($sameLists && $cached['updatedAt'] === $revision['updatedAt']) {
            return $cached;
        }

        // An identical download still advances the timestamp of the last usable copy.
        $lists = $sameLists ? $cached['lists'] : $this->load($revision, $cached !== null);
        if ($lists === null) {
            return $cached;
        }

        $snapshot = $revision + ['lists' => $lists];
        $this->cache($snapshot);

        return $snapshot;
    }

    /**
     * Only delay retries on a server that can still check registrations locally.
     *
     * @param Revision $revision
     * @return Lists|null
     */
    private function load(array $revision, bool $hasFallback): ?array
    {
        if ($hasFallback && $this->localCache->get(self::FAILED_REVISION) === $revision) {
            return null;
        }

        try {
            $json = $this->disks->disk(self::DISK)->get("lists-{$revision['slot']}.json");
            if ($json === null || hash('sha256', $json) !== $revision['hash']) {
                throw new RuntimeException('Missing or incomplete StopForumSpam blocklists.');
            }

            // Only locally generated PHP is executable. The shared disk holds data only.
            $lists = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $lists['domains'] = array_fill_keys($lists['domains'], true);

            return $lists;
        } catch (\Exception $e) {
            $this->log->warning('[FoF Anti Spam] Could not load blocklists: '.$e->getMessage());

            if ($hasFallback) {
                $this->localCache->put(self::FAILED_REVISION, $revision, self::RETRY_SECONDS);
            }

            return null;
        }
    }

    /** @param Snapshot $snapshot */
    private function cache(array $snapshot): void
    {
        try {
            $this->files->dumpFile($this->path, '<?php return '.var_export($snapshot, true).";\n");
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($this->path, true);
            }
        } catch (IOExceptionInterface $e) {
            $this->log->warning('[FoF Anti Spam] Could not cache blocklists: '.$e->getMessage());
        }
    }
}
