<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Job;

use Flarum\Queue\AbstractJob;
use Flarum\Settings\DatabaseSettingsRepository;
use Flarum\Settings\DefaultSettingsRepository;
use FoF\AntiSpam\Api\SfsClient;
use FoF\AntiSpam\SfsMode;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;

class ReportSpammerJob extends AbstractJob
{
    public function __construct(public string $username, public string $email, public string $ipAddress)
    {
    }

    public function handle(DatabaseSettingsRepository $database, Container $container, LoggerInterface $log): void
    {
        // A long-running worker may have cached the settings before the switch to offline.
        $settings = new DefaultSettingsRepository($database, $container->make('flarum.settings.default'));

        if (! SfsMode::canReport($settings)) {
            return;
        }

        try {
            $container->make(SfsClient::class)->report([
                'ip_addr' => $this->ipAddress,
                'username' => $this->username,
                'email' => $this->email,
            ]);
        } catch (\Throwable $e) {
            $log->error("[FoF Anti Spam] Failed to report spammer to StopForumSpam: {$e->getMessage()}");
        }
    }
}
