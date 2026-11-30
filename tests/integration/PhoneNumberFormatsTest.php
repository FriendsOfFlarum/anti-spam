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
use Flarum\Flags\Flag;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * The two spam posts are verbatim from a live forum.
 */
class PhoneNumberFormatsTest extends TestCase
{
    private const string COLONS = 'Hai Sobat BRI, tidak perlu khawatir akun BRImo akun terblokir Segera hubungi layanan di +62 (0815:9933:929) melalui WhatsApp bank BRi apabila salah memasukkan password atau PIN transaksi sebanyak 3 kali berturut';

    private const string NO_PLUS = 'Cara mengatasi lupa User ID / Username BRImo anda hubungi layanan WhatsApp BRi di 62815 993 3929 atau melialui Call Center BRI Life di 620815 993 3929 dilakukan secara mandiri melalui aplikasi/website resmi atau dengan menghubungi layanan pelanggan resmi';

    protected function setup(): void
    {
        parent::setup();

        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'new_user', 'email' => 'new@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()],
            ],
        ]);
    }

    private function freshUserPosts(string $content): Post
    {
        $response = $this->send(
            $this->request('POST', '/api/discussions', [
                'authenticatedAs' => 3,
                'json' => ['data' => ['type' => 'discussions', 'attributes' => [
                    'title' => 'Hello there',
                    'content' => $content,
                ]]],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        return Post::where('user_id', 3)->orderBy('id', 'desc')->firstOrFail();
    }

    #[Test]
    public function a_number_separated_by_colons_is_held_at_the_default_thresholds()
    {
        $post = $this->freshUserPosts(self::COLONS);

        $this->assertFalse((bool) $post->is_approved);

        $flag = Flag::where('post_id', $post->id)->where('type', 'spam')->firstOrFail();
        $this->assertStringContainsString('phone number', $flag->reason_detail);
    }

    #[Test]
    public function numbers_without_a_plus_after_a_phone_word_are_held_at_the_default_thresholds()
    {
        $post = $this->freshUserPosts(self::NO_PLUS);

        $this->assertFalse((bool) $post->is_approved);

        $flag = Flag::where('post_id', $post->id)->where('type', 'spam')->firstOrFail();
        $this->assertStringContainsString('2 phone numbers', $flag->reason_detail);
    }

    #[Test]
    public function a_phone_word_does_not_reach_a_number_in_the_next_paragraph()
    {
        $post = $this->freshUserPosts("WhatsApp broke again\n\n1234567890 is my order");

        $this->assertTrue((bool) $post->is_approved);
    }

    #[Test]
    public function a_phone_word_reaches_a_number_on_the_next_line()
    {
        $post = $this->freshUserPosts("Hubungi WhatsApp:\n62815 993 3929");

        $this->assertFalse((bool) $post->is_approved);
    }

    #[Test]
    public function a_number_found_with_and_without_its_prefix_counts_once()
    {
        $this->setting('fof-anti-spam.content-filter.spam_threshold', 90);

        $post = $this->freshUserPosts("WhatsApp 33 6 00 12 34 56\n\n2026 update");

        $flag = Flag::where('post_id', $post->id)->where('type', 'spam')->firstOrFail();
        $this->assertSame('50', $flag->reason);
    }

    #[Test]
    public function a_number_after_a_country_code_without_a_plus_counts_once()
    {
        $this->setting('fof-anti-spam.content-filter.detect_local_phones', true);
        $this->setting('fof-anti-spam.content-filter.spam_threshold', 90);

        $post = $this->freshUserPosts('WhatsApp 62 0815 9933 9290 sekarang');

        $flag = Flag::where('post_id', $post->id)->where('type', 'spam')->firstOrFail();
        $this->assertSame('50', $flag->reason);
    }

    #[Test]
    public function numbers_without_a_plus_are_not_looked_for_when_phone_numbers_are_not()
    {
        $this->setting('fof-anti-spam.content-filter.detect_phones', false);

        $post = $this->freshUserPosts(self::NO_PLUS);

        $this->assertTrue((bool) $post->is_approved);
    }
}
