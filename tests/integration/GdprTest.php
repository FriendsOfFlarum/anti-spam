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

use Flarum\Gdpr\Data\User as UserData;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Testing\InteractsWithGdpr;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * Anti-spam registers no data type for registration_ip: GDPR's own user data type exports it and
 * clears it on erasure. These tests fail if that stops being true.
 */
class GdprTest extends TestCase
{
    use InteractsWithGdpr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                ['id' => 5, 'username' => 'registrant', 'email' => 'registrant@machine.local', 'is_email_confirmed' => 1, 'registration_ip' => '203.0.113.9'],
            ],
        ]);
    }

    #[Test]
    public function registration_ip_is_declared_as_pii_by_anti_spam()
    {
        $response = $this->send(
            $this->request('GET', '/api/gdpr-datatypes/user-columns', ['authenticatedAs' => 1])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $data = json_decode((string) $response->getBody(), true)['data'];

        $this->assertArrayHasKey('registration_ip', $data['allColumns']);
        $this->assertContains('registration_ip', $data['piiKeys']);
        $this->assertSame('fof-anti-spam', $data['piiKeyExtensions']['registration_ip'] ?? null);
    }

    #[Test]
    public function registration_ip_is_part_of_the_users_export()
    {
        $export = $this->gdprDataType(UserData::class, 5)->export();

        $this->assertSame('203.0.113.9', json_decode($export['user.json'], true)['registration_ip'] ?? null);
    }

    #[Test]
    public function anonymising_the_user_clears_registration_ip()
    {
        $request = new ErasureRequest();
        $request->id = 1;

        $this->gdprDataType(UserData::class, 5, $request)->anonymize();

        $this->assertNull(User::query()->findOrFail(5)->registration_ip);
    }
}
