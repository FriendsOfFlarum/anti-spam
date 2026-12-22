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

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use FoF\AntiSpam\Api\SfsClient;
use FoF\AntiSpam\Job\ReportSpammerJob;
use FoF\AntiSpam\SfsMode;
use FoF\AntiSpam\StopForumSpam;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class SfsModeTest extends TestCase
{
    use FakesStopForumSpam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam');
    }

    private function save(array $settings): int
    {
        return $this->send($this->request('POST', '/api/settings', [
            'authenticatedAs' => 1,
            'json' => $settings,
        ]))->getStatusCode();
    }

    #[Test]
    public function the_mode_can_be_changed_or_omitted()
    {
        $settings = $this->app()->getContainer()->make(SettingsRepositoryInterface::class);

        foreach (SfsMode::cases() as $mode) {
            $this->assertSame(204, $this->save([SfsMode::SETTING => $mode->value]));
            $this->assertSame($mode->value, $settings->get(SfsMode::SETTING));
        }

        $this->assertSame(204, $this->save(['fof-anti-spam.username' => '1']));
    }

    #[Test]
    #[TestWith(['offline'])]
    #[TestWith(['disabled'])]
    public function a_stale_online_replica_cannot_authorize_lookups_or_reports(string $mode)
    {
        $this->fakeStopForumSpam();
        $this->setting(SfsClient::KEY, 'test-key');
        $container = $this->app()->getContainer();
        $this->assertSame('online', $container->make(SettingsRepositoryInterface::class)->get(SfsMode::SETTING));

        $connection = function (string $mode): PDO {
            $pdo = new PDO('sqlite::memory:');
            $pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
            $insert = $pdo->prepare('INSERT INTO settings VALUES (?, ?)');
            $insert->execute([SfsMode::SETTING, $mode]);
            $insert->execute([SfsClient::KEY, 'test-key']);

            return $pdo;
        };
        $database = new SQLiteConnection($connection($mode));
        $database->setReadPdo($connection('online'));
        $container->instance(ConnectionInterface::class, $database);

        $container->make(StopForumSpam::class)->shouldPreventRegistration('192.0.2.1', 'user@example.test', 'someone');
        $container->call([new ReportSpammerJob('someone', 'user@example.test', '192.0.2.1'), 'handle']);

        $this->assertSame([], $this->sfsLookups());
        $this->assertSame([], $this->sfsReports());
        $this->assertFalse($container->resolved(SfsClient::class));
    }

    #[Test]
    public function numeric_settings_keep_flarums_length_limit()
    {
        $settings = [42 => str_repeat('a', 65_001)];

        $this->assertSame(422, $this->save($settings));
        $this->assertSame(422, $this->save($settings + [SfsMode::SETTING => 'offline']));
    }

    #[Test]
    #[TestWith(['invalid'])]
    #[TestWith([''])]
    #[TestWith([null])]
    #[TestWith([['online']])]
    public function an_invalid_mode_cannot_replace_the_saved_mode(mixed $value)
    {
        $this->setting(SfsMode::SETTING, 'offline');

        $this->assertSame(422, $this->save([SfsMode::SETTING => $value]));
        $this->assertSame('offline', $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get(SfsMode::SETTING));
    }
}
