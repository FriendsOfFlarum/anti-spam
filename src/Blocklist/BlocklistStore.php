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
use Symfony\Component\Filesystem\Filesystem;

class BlocklistStore
{
    private string $path;

    public function __construct(Paths $paths, private Filesystem $files)
    {
        $this->path = $paths->storage.'/fof-anti-spam/blocklists.php';
    }

    /**
     * Publish all four lists together. Callers must validate and lowercase the entries first.
     *
     * @param array{networks: list<string>, domains: list<string>, partialDomains: list<string>, usernames: list<string>} $lists
     */
    public function replace(array $lists): void
    {
        $lists['domains'] = array_fill_keys($lists['domains'], true);
        $generatedAt = Carbon::now()->timestamp;

        $this->files->dumpFile($this->path, '<?php return '.var_export([$generatedAt, $lists], true).";\n");
        // Keep the timestamps identical even when writing crosses a second boundary.
        $this->files->touch($this->path, $generatedAt);
    }

    /** The last update on disk, even if OPcache still serves the previous lists. */
    public function updatedAt(): ?Carbon
    {
        $timestamp = is_file($this->path) ? filemtime($this->path) : false;

        return $timestamp === false ? null : Carbon::createFromTimestampUTC($timestamp);
    }

    /**
     * Return null before the first download. Stale lists remain usable if a refresh fails.
     *
     * @return array{networks: list<string>, domains: array<string, true>, partialDomains: list<string>, usernames: list<string>}|null
     */
    public function read(): ?array
    {
        if (! is_file($this->path)) {
            return null;
        }

        [$generatedAt, $lists] = include $this->path;

        // The scheduler cannot clear PHP-FPM's OPcache. Pick up a newer file on the next read.
        if (filemtime($this->path) > $generatedAt && function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->path, true);
        }

        return $lists;
    }
}
