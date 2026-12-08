<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Console;

use Carbon\Carbon;
use Flarum\Console\AbstractCommand;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\AntiSpam\Model\BlockedRegistration;

class PruneBlockedRegistrationsCommand extends AbstractCommand
{
    /**
     * Small batches keep each delete short, so the first run on a table that has grown for years
     * blocks writes to it only briefly at a time.
     */
    public static int $batchSize = 1000;

    /**
     * Anything longer is "keep forever" in practice, and a cutoff thousands of years back is not a
     * timestamp PostgreSQL accepts.
     */
    public const int MAX_DAYS = 36500;

    public function __construct(
        protected SettingsRepositoryInterface $settings
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('fof:anti-spam:prune-blocked-registrations')
            ->setDescription('Delete blocked registration records older than the configured retention period.');
    }

    protected function fire(): int
    {
        // A value that isn't a whole number keeps everything rather than being rounded, since
        // rounding down would delete records the admin meant to keep.
        $days = filter_var($this->settings->get('fof-anti-spam.blockedRegistrationRetentionDays'), FILTER_VALIDATE_INT);

        if ($days === false || $days <= 0 || $days > self::MAX_DAYS) {
            $this->info('Blocked registrations are kept indefinitely; nothing to delete.');

            return 0;
        }

        $cutoff = Carbon::now()->subDays($days);
        $deleted = 0;

        do {
            $ids = BlockedRegistration::query()
                ->where('attempted_at', '<', $cutoff)
                ->orderBy('attempted_at')
                ->limit(self::$batchSize)
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                $deleted += BlockedRegistration::query()->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === self::$batchSize);

        $this->info("Deleted {$deleted} blocked registrations older than {$days} days.");

        return 0;
    }
}
