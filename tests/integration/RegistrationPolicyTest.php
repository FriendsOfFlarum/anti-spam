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

use Flarum\Extend;
use Flarum\Foundation\ErrorHandling\LogReporter;
use Flarum\Testing\integration\TestCase;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use FoF\AntiSpam\Api\SfsClient;
use FoF\AntiSpam\Blocklist\BlocklistStore;
use FoF\AntiSpam\Extend\RegistrationPolicy;
use FoF\AntiSpam\Model\BlockedRegistration;
use FoF\AntiSpam\Registration\Decision;
use FoF\AntiSpam\Registration\PolicyInterface;
use FoF\AntiSpam\Registration\RegistrationAttempt;
use FoF\AntiSpam\SfsMode;
use FoF\AntiSpam\StopForumSpam;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

class RegistrationPolicyTest extends TestCase
{
    use FakesStopForumSpam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStopForumSpam();
        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam');
        $this->extend((new Extend\Csrf())->exemptRoute('register')->exemptRoute('users.create'));
        $this->setting(SfsClient::KEY, 'test-key');
    }

    private function policy(Decision $decision): RecordingPolicy
    {
        $this->extend(new RegistrationPolicy(RecordingPolicy::class));
        $policy = new RecordingPolicy($decision);
        $this->app()->getContainer()->instance(RecordingPolicy::class, $policy);

        return $policy;
    }

    private function register(array $extra = []): int
    {
        return $this->send(
            $this->request('POST', '/api/users', [
                'json' => ['data' => ['type' => 'users', 'attributes' => $extra + [
                    'username' => 'visitor',
                    'email' => 'visitor@example.com',
                    'password' => 'too-obscure',
                ]]],
            ])->withHeader('User-Agent', 'Test Browser')
        )->getStatusCode();
    }

    #[Test]
    #[TestWith(['disabled', true])]
    #[TestWith(['online', false])]
    public function a_policy_can_block_without_a_lookup(string $mode, bool $lookup)
    {
        $this->setting(SfsMode::SETTING, $mode);
        $this->setting('fof-anti-spam.sfs-lookup', $lookup);
        $policy = $this->policy(Decision::block());

        $this->assertSame(422, $this->register(['nickname' => 'Visitor']));
        $this->assertSame('127.0.0.1', $policy->attempt->ip);
        $request = $policy->attempt->request;
        $this->assertSame('Test Browser', $request->getHeaderLine('User-Agent'));
        $this->assertSame('Visitor', $request->getParsedBody()['data']['attributes']['nickname']);
        $this->assertNull($policy->attempt->sfsResponse);
        $this->assertSame([], $this->sfsLookups());
        $this->assertSame([], $this->sfsReports());

        $block = BlockedRegistration::sole();
        $this->assertSame(['reasons' => ['policy'], 'context' => []], json_decode($block->reasons, true));
        $this->assertSame('{}', $block->data);
        $this->assertNull($block->provider_data);
    }

    #[Test]
    #[TestWith(['flarum'])]
    #[TestWith(['github'])]
    public function a_policy_only_block_keeps_form_fields_and_provider_payloads_out_of_the_log(string $provider)
    {
        $this->prepareDatabase([
            User::class => [['id' => 3, 'username' => 'moderator', 'email' => 'mod@example.com', 'is_email_confirmed' => true]],
            'group_user' => [['user_id' => 3, 'group_id' => 4]],
            'group_permission' => [['permission' => 'fof-anti-spam.viewBlockedRegistrations', 'group_id' => 4]],
        ]);
        $this->setting(SfsMode::SETTING, 'disabled');
        $this->policy(Decision::block());
        $fields = ['inviteCode' => 'private-invitation', 'fof_as_token' => 'private-form-token'];

        if ($provider === 'github') {
            $token = RegistrationToken::generate($provider, '1234', [], ['access_token' => 'private-credential']);
            $token->save();
            $fields['token'] = $token->token;
        }

        $this->assertSame(422, $this->register($fields));
        $this->assertNull(BlockedRegistration::sole()->provider_data);

        $log = $this->send($this->request('GET', '/api/blocked-registrations', ['authenticatedAs' => 3]));
        $this->assertSame(200, $log->getStatusCode());
        $this->assertStringNotContainsString('private-', (string) $log->getBody());
        $entry = json_decode((string) $log->getBody(), true)['data'][0]['attributes'];
        $this->assertSame($provider, $entry['provider']);
        $this->assertNull($entry['providerData']);
    }

    #[Test]
    public function the_explanation_is_shown_to_the_admin_and_kept_out_of_the_signup_response()
    {
        $this->setting(SfsMode::SETTING, 'disabled');
        $this->policy(Decision::block('Forum score below threshold'));

        $response = $this->send($this->request('POST', '/register', [
            'json' => ['username' => 'visitor', 'email' => 'visitor@example.com', 'password' => 'too-obscure'],
        ]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringNotContainsString('Forum score below threshold', (string) $response->getBody());
        $this->assertSame(
            $this->app()->getContainer()->make('translator')->trans('fof-anti-spam.forum.message.registration.blocked'),
            json_decode((string) $response->getBody(), true)['errors'][0]['detail']
        );

        $log = $this->send($this->request('GET', '/api/blocked-registrations', ['authenticatedAs' => 1]));
        $entry = json_decode((string) $log->getBody(), true)['data'][0]['attributes'];
        $reasons = json_decode($entry['reasons'], true);
        $this->assertSame(['policy'], $reasons['reasons']);
        $this->assertSame('Forum score below threshold', $reasons['context']['policyExplanation']);
    }

    #[Test]
    public function direct_checks_without_a_request_only_apply_the_builtin_rules()
    {
        $this->knownSpammer('visitor');
        $policy = $this->policy(Decision::allow());
        $sfs = $this->app()->getContainer()->make(StopForumSpam::class);

        $this->assertTrue($sfs->shouldPreventRegistration('192.0.2.1', 'visitor@example.com', 'visitor'));
        $this->assertNull($policy->attempt);
        $this->assertSame(1, BlockedRegistration::count());
    }

    #[Test]
    public function a_policy_can_override_a_match_without_recording_or_reporting_it()
    {
        $this->knownSpammer('visitor');
        $policy = $this->policy(Decision::allow());

        $this->assertSame(201, $this->register());
        $this->assertTrue($policy->attempt->sfsResponse->success);
        $this->assertTrue($policy->attempt->sfsResponse->ip->blacklisted);
        $this->assertTrue($policy->attempt->sfsResponse->email->blacklisted);
        $this->assertCount(1, $this->sfsLookups());
        $this->assertSame(0, BlockedRegistration::count());
        $this->assertSame([], $this->sfsReports());
    }

    #[Test]
    public function deferring_does_not_cancel_an_earlier_allow()
    {
        $this->knownSpammer('visitor');
        $this->extend(new RegistrationPolicy(AllowPolicy::class));
        $this->policy(Decision::defer());

        $this->assertSame(201, $this->register());
        $this->assertSame(0, BlockedRegistration::count());
    }

    #[Test]
    public function allowing_an_attempt_does_not_skip_signup_validation()
    {
        $this->knownSpammer('visitor');
        $this->policy(Decision::allow());

        $this->assertSame(422, $this->register(['email' => 'invalid']));
        $this->assertSame(0, BlockedRegistration::count());
        $this->assertSame([], $this->sfsReports());
    }

    #[Test]
    public function a_policy_can_see_a_match_that_the_forums_settings_ignore()
    {
        $this->setting('fof-anti-spam.username', false);
        $this->knownSpammer('visitor', ['ip' => null, 'email' => null]);
        $policy = $this->policy(Decision::defer());

        $this->assertSame(201, $this->register());
        $this->assertTrue($policy->attempt->sfsResponse->username->blacklisted);
        $this->assertSame(0, BlockedRegistration::count());
    }

    #[Test]
    #[TestWith([false, ['blacklisted', 'confidence', 'frequency']])]
    #[TestWith([true, ['blacklisted', 'confidence', 'frequency', 'policy']])]
    public function a_matching_lookup_produces_one_record_and_one_report(bool $policyBlocks, array $expectedReasons)
    {
        $this->knownSpammer('visitor');
        $this->policy($policyBlocks ? Decision::block('Local rule matched') : Decision::defer());

        $this->assertSame(422, $this->register());
        $block = BlockedRegistration::sole();
        $this->assertArrayNotHasKey('password', json_decode($block->provider_data, true));
        $reasons = json_decode($block->reasons, true)['reasons'];
        $this->assertSame($expectedReasons, $reasons);
        $this->assertCount(1, $this->sfsReports());
        $this->assertStringNotContainsString('Local rule matched', json_encode($this->sfsReports()));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_policy_alone_cannot_report_a_visitor_even_if_their_email_appears_in_a_lookup(bool $success)
    {
        $this->knownSpammer('visitor', [
            'success' => $success,
            'ip' => null,
            'email' => ['frequency' => 1, 'confidence' => 1.0, 'blacklisted' => 0],
            'username' => null,
        ]);
        $policy = $this->policy(Decision::block());

        $this->assertSame(422, $this->register());
        $this->assertSame($success, $policy->attempt->sfsResponse->success);
        $block = BlockedRegistration::sole();
        $this->assertSame($success, json_decode($block->data, true)['success']);
        $this->assertSame(['policy'], json_decode($block->reasons, true)['reasons']);
        $this->assertSame([], $this->sfsReports());
    }

    #[Test]
    public function a_policy_sees_the_oauth_identity_and_offline_matches_on_the_forum_route()
    {
        $this->setting(SfsMode::SETTING, 'offline');
        $this->setting('fof-anti-spam.username', true);
        $policy = $this->policy(Decision::allow());
        $store = $this->createStub(BlocklistStore::class);
        $store->method('read')->willReturn([
            'networks' => ['127.0.0.0/8'],
            'domains' => ['listed.test' => true],
            'partialDomains' => [],
            'usernames' => ['listed'],
        ]);
        $this->app()->getContainer()->instance(BlocklistStore::class, $store);
        $token = RegistrationToken::generate('github', '1234', [
            'username' => 'listed_name',
            'email' => 'user@listed.test',
        ], []);
        $token->save();

        // Core builds the internal users.create request from the server environment.
        $server = $_SERVER;

        try {
            $_SERVER['HTTP_USER_AGENT'] = 'Forum Browser';
            $response = $this->send($this->request('POST', '/register', [
                'json' => ['token' => $token->token, 'username' => 'visitor', 'email' => 'visitor@example.com'],
            ]));
        } finally {
            $_SERVER = $server;
        }

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $request = $policy->attempt->request;
        $this->assertSame('Forum Browser', $request->getHeaderLine('User-Agent'));
        $this->assertSame('visitor@example.com', $request->getParsedBody()['data']['attributes']['email']);
        $this->assertSame('github', $policy->attempt->provider);
        $this->assertSame('listed_name', $policy->attempt->username);
        $this->assertSame('user@listed.test', $policy->attempt->email);
        $this->assertTrue($policy->attempt->sfsResponse->ip->blacklisted);
        $this->assertTrue($policy->attempt->sfsResponse->email->blacklisted);
        $this->assertTrue($policy->attempt->sfsResponse->username->blacklisted);
        $this->assertSame([], $this->sfsLookups());
        $this->assertSame([], $this->sfsReports());
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_block_wins_in_either_extension_order(bool $allowFirst)
    {
        $policies = [new RegistrationPolicy(AllowPolicy::class), new RegistrationPolicy(RecordingPolicy::class)];
        $this->extend(...($allowFirst ? $policies : array_reverse($policies)));
        $container = $this->app()->getContainer();
        $allow = new AllowPolicy();
        $container->instance(AllowPolicy::class, $allow);
        $container->instance(RecordingPolicy::class, new RecordingPolicy(Decision::block()));

        $this->assertSame(422, $this->register());
        $this->assertSame($allowFirst, $allow->called);
        $this->assertSame(['policy'], json_decode(BlockedRegistration::sole()->reasons, true)['reasons']);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_policy_error_aborts_registration_without_recording_or_reporting_spam(bool $duringResolution)
    {
        $this->knownSpammer('visitor');
        $this->extend(new RegistrationPolicy(AllowPolicy::class));
        $later = $this->policy(Decision::allow());
        $container = $this->app()->getContainer();
        $failure = new RuntimeException('Policy failed');

        if ($duringResolution) {
            $container->bind(AllowPolicy::class, fn () => throw $failure);
        } else {
            $policy = $this->createStub(AllowPolicy::class);
            $policy->method('decide')->willThrowException($failure);
            $container->instance(AllowPolicy::class, $policy);
        }

        $reporter = $this->createMock(LogReporter::class);
        $reporter->expects($this->once())->method('report')->with($this->identicalTo($failure));
        $container->instance(LogReporter::class, $reporter);

        $this->assertSame(500, $this->register());
        $this->assertNull($later->attempt);
        $this->assertFalse(User::where('username', 'visitor')->exists());
        $this->assertSame(0, BlockedRegistration::count());
        $this->assertSame([], $this->sfsReports());
    }

    #[Test]
    public function a_policy_cannot_override_the_honeypot()
    {
        $this->setting('fof-anti-spam.honeypot.enabled', true);
        $policy = $this->policy(Decision::allow());

        $this->assertSame(422, $this->register(['fof_as_comment' => 'filled']));
        $this->assertNull($policy->attempt);
    }

    #[Test]
    public function a_policy_does_not_run_when_an_admin_creates_an_account()
    {
        $policy = $this->policy(Decision::block());
        $response = $this->send($this->request('POST', '/api/users', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'users', 'attributes' => [
                'username' => 'new_user', 'email' => 'new@example.com', 'password' => 'too-obscure',
            ]]],
        ]));

        $this->assertSame(201, $response->getStatusCode());
        $this->assertNull($policy->attempt);
    }
}

class RecordingPolicy implements PolicyInterface
{
    public ?RegistrationAttempt $attempt = null;

    public function __construct(private Decision $decision)
    {
    }

    public function decide(RegistrationAttempt $attempt): Decision
    {
        $this->attempt = $attempt;

        return $this->decision;
    }
}

class AllowPolicy implements PolicyInterface
{
    public bool $called = false;

    public function decide(RegistrationAttempt $attempt): Decision
    {
        $this->called = true;

        return Decision::allow();
    }
}
