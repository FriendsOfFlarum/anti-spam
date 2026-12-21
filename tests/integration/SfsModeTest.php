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
use FoF\AntiSpam\SfsMode;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class SfsModeTest extends TestCase
{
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
