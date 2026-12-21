<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam;

use Carbon\Carbon;
use Flarum\Ai\Extend\Ai as AiFeatures;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Resource\UserResource;
use Flarum\Audit\Extend\Audit;
use Flarum\Extend;
use Flarum\Foundation\AbstractValidator;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Flarum\Frontend\Document;
use Flarum\Gdpr\Extend\UserData as GdprUserData;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Settings\SettingsValidator;
use Flarum\User\Event\Saving as UserSaving;
use Flarum\User\User;
use FoF\AntiSpam\Event\MarkedUserAsSpammer;
use FoF\AntiSpam\Event\PostWasFlaggedAsSpam;
use FoF\AntiSpam\Event\RegistrationWasBlocked;
use FoF\AntiSpam\Extend\ContentFilter as ContentFilterExtender;
use FoF\Masquerade\Answer as MasqueradeAnswer;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use League\Flysystem\Visibility;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/less/forum.less'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->jsDirectory(__DIR__.'/js/dist/admin')
        ->css(__DIR__.'/less/admin.less')
        ->content(function (Document $document): void {
            $offline = SfsMode::current(resolve(SettingsRepositoryInterface::class)) === SfsMode::Offline;
            $document->payload['fof-anti-spam.blocklistsUpdatedAt'] = $offline
                ? resolve(Blocklist\BlocklistStore::class)->updatedAt()?->toIso8601String()
                : null;
        }),

    (new Extend\Filesystem())
        ->disk(Blocklist\BlocklistStore::DISK, fn (Paths $paths) => [
            'root' => $paths->storage.'/fof-anti-spam',
            'visibility' => Visibility::PRIVATE,
        ]),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\Routes('api'))
        ->post('/users/{id}/spamblock', 'users.spamblock', Api\Controllers\MarkAsSpammerController::class)
        ->get('/fof/anti-spam/statistics', 'fof-anti-spam.statistics', Api\Controllers\BlockedRegistrationStatsController::class),

    (new Extend\ApiResource(ForumResource::class))
        ->fields(Api\AddForumFields::class),

    (new Extend\ApiResource(UserResource::class))
        ->fields(Api\AddUserPermissions::class)
        ->fields(Api\AddUserRegistrationIp::class)
        ->fields(Api\AddHoneypotFields::class),

    (new Extend\SearchDriver(DatabaseSearchDriver::class))
        ->addSearcher(Model\BlockedRegistration::class, Search\BlockedRegistrationSearcher::class)
        ->setFulltext(Search\BlockedRegistrationSearcher::class, Search\FulltextFilter::class)
        ->addFilter(Search\BlockedRegistrationSearcher::class, Search\Filter\AttemptedAtFilter::class)
        ->addFilter(Search\BlockedRegistrationSearcher::class, Search\Filter\EmailFilter::class)
        ->addFilter(Search\BlockedRegistrationSearcher::class, Search\Filter\IpFilter::class)
        ->addFilter(Search\BlockedRegistrationSearcher::class, Search\Filter\ProviderFilter::class)
        ->addFilter(Search\BlockedRegistrationSearcher::class, Search\Filter\ReasonFilter::class)
        ->addFilter(Search\BlockedRegistrationSearcher::class, Search\Filter\UsernameFilter::class),

    (new Extend\Model(User::class))
        ->cast('email_changed_at', 'datetime')
        ->cast('password_changed_at', 'datetime'),

    (new Extend\Policy())
        ->modelPolicy(User::class, Access\UserPolicy::class),

    // Registration is checked on the API stack: the forum's /register route only proxies to the
    // users.create endpoint, so hooking the API covers both it and direct API registration.
    // Core throttles posting but not account creation.
    (new Extend\ThrottleApi())
        ->set('fofAntiSpamRegistration', Throttler\RegistrationThrottler::class),

    (new Extend\Middleware('api'))
        ->add(Middleware\CheckRegistrationMiddleware::class),

    (new Extend\Validator(SettingsValidator::class))
        ->configure(function (AbstractValidator $flarumValidator, Validator $validator): void {
            // appendRules() renumbers numeric setting keys. Keep Flarum's rules keyed as submitted.
            $rules = $validator->getRulesWithoutPlaceholders();
            $key = str_replace('.', '\.', SfsMode::SETTING);
            $rules[$key] = [...($rules[$key] ?? []), 'sometimes', 'required', Rule::enum(SfsMode::class)];
            $validator->setRules($rules);
        }),

    (new Extend\Settings())
        ->default('fof-anti-spam.regionalEndpoint', 'closest')
        ->default(SfsMode::SETTING, SfsMode::Online->value)
        ->default('fof-anti-spam.sfs-lookup', true)
        ->default('fof-anti-spam.username', false)
        ->default('fof-anti-spam.ip', true)
        ->default('fof-anti-spam.email', true)
        ->default('fof-anti-spam.emailhash', false)
        ->default('fof-anti-spam.frequency', 5)
        ->default('fof-anti-spam.confidence', 70.0)
        ->default('fof-anti-spam.blockTorExitNodes', false)
        // Opt in. Empty means ASN is recorded but never acted on.
        ->default('fof-anti-spam.blockedAsns', '')
        // 0 means no limit, which is the behaviour that shipped.
        ->default('fof-anti-spam.maxListingAgeDays', 0)
        // Deleting records is opt in.
        ->default('fof-anti-spam.blockedRegistrationRetentionDays', 0)
        // The honeypot is opt in: turning it on changes who can sign up.
        ->default('fof-anti-spam.honeypot.enabled', false)
        ->default('fof-anti-spam.honeypot.strict', false)
        // Seconds from the page being served to the form coming back. A person takes longer.
        ->default('fof-anti-spam.honeypot.minSeconds', 3)
        // Seconds between account creations from one address. 0 disables it.
        ->default('fof-anti-spam.registrationThrottleSeconds', 30)
        ->default('fof-anti-spam.actions.deleteUser', false)
        ->default('fof-anti-spam.actions.deletePosts', false)
        ->default('fof-anti-spam.actions.deleteDiscussions', false)
        // A JSON list of tag IDs; '[]' is what the read sites treat as "don't move".
        ->default('fof-anti-spam.actions.moveDiscussionsToTags', '[]')
        ->default('fof-anti-spam.api_key', '')
        ->default('fof-anti-spam.reportToStopForumSpam', true)
        ->default('fof-anti-spam.report_blocked_registrations', true)
        // Content filter defaults
        // Empty means no account was chosen, and automatic flags are raised by the first admin.
        ->default('fof-anti-spam.moderation.system_user_id', '')
        ->default('fof-anti-spam.content-filter.enabled', true)
        // Off by default: turning it on changes behaviour for every existing member, which is
        // an admin's decision to make rather than one to inherit on upgrade.
        ->default('fof-anti-spam.content-filter.monitor_all_users', false)
        ->default('fof-anti-spam.content-filter.monitor_post_count', 5)
        ->default('fof-anti-spam.content-filter.monitor_hours_old', 24)
        // A stolen account is usually one its owner stopped using.
        ->default('fof-anti-spam.content-filter.monitor_dormant_days', ContentFilter\MonitoredUsers::DEFAULT_DORMANT_DAYS)
        // Off by default: members change passwords for ordinary reasons far more often than
        // thieves do, and each change would put their next posts through the filter.
        ->default('fof-anti-spam.content-filter.monitor_after_password_change', false)
        ->default('fof-anti-spam.content-filter.detect_phones', true)
        // Opt in: without a country code, a number is harder to tell from a date or an ID.
        ->default('fof-anti-spam.content-filter.detect_local_phones', false)
        ->default('fof-anti-spam.content-filter.detect_emails', true)
        ->default('fof-anti-spam.content-filter.detect_urls', true)
        ->default('fof-anti-spam.content-filter.spam_threshold', 50)
        // Deliberately below spam_threshold: scores in between are flagged for a moderator to
        // look at without being hidden, which is the only way a weak signal can be useful.
        ->default('fof-anti-spam.content-filter.flag_threshold', 30)
        ->default('fof-anti-spam.content-filter.auto_unapprove', true)
        ->default('fof-anti-spam.content-filter.auto_flag', true)
        ->default('fof-anti-spam.content-filter.allowed_domains', '')
        // A new account's posts beyond this many within burst_minutes are held. 0 turns it off.
        ->default('fof-anti-spam.content-filter.burst_post_count', ContentFilter\Detectors\PostBurstDetector::DEFAULT_POSTS)
        ->default('fof-anti-spam.content-filter.burst_minutes', ContentFilter\Detectors\PostBurstDetector::DEFAULT_MINUTES)
        ->default('fof-anti-spam.content-filter.detect_repeats', true)
        ->default('fof-anti-spam.content-filter.hold_after_catch', true)
        // Empty means no domain is held, which is the behaviour that shipped.
        ->default('fof-anti-spam.content-filter.held_email_domains', '')
        ->default('fof-anti-spam.content-filter.blocked_words', '')
        ->default('fof-anti-spam.content-filter.advanced_block_patterns', '[]')
        // Below spam_threshold, so the AI's word alone flags a post for a moderator but does
        // not hide it, unless the model is at least ai_hide_confidence sure.
        ->default('fof-anti-spam.content-filter.ai_score', ContentFilter\Detectors\AiDetector::DEFAULT_SCORE)
        ->default('fof-anti-spam.content-filter.ai_hide_confidence', ContentFilter\Detectors\AiDetector::DEFAULT_HIDE_CONFIDENCE)
        ->default('fof-anti-spam.content-filter.ai_hold', true),

    (new Extend\ServiceProvider())
        ->register(Providers\SfsProvider::class)
        ->register(Providers\ContentFilterProvider::class),

    (new Extend\Event())
        // Before the content check, which leaves a post already held to whatever holds it.
        ->subscribe(Listener\HoldPostsByEmailDomain::class)
        ->subscribe(Listener\CheckPostContent::class)
        ->subscribe(Listener\CheckDiscussionContent::class)
        ->subscribe(Listener\RecordModerationOutcomes::class)
        ->listen(UserSaving::class, Listener\CheckUsernameContent::class)
        ->listen(RegistrationWasBlocked::class, Listener\ReportBlockedRegistration::class)
        ->subscribe(Listener\RecordCredentialChange::class),

    new Extend\ApiResource(Api\Resource\BlockedRegistrationResource::class),

    (new Extend\Console())
        ->command(Console\SettleHeldPostsCommand::class)
        ->schedule(Console\SettleHeldPostsCommand::class, function (ScheduledEvent $event): void {
            $event->everyFiveMinutes();
        })
        ->command(Console\UpdateBlocklistsCommand::class)
        ->schedule(Console\UpdateBlocklistsCommand::class, function (ScheduledEvent $event): void {
            $offline = SfsMode::current(resolve(SettingsRepositoryInterface::class)) === SfsMode::Offline;
            $event->when($offline)->withoutOverlapping();

            $publishedAt = $offline ? resolve(Blocklist\BlocklistStore::class)->publishedAt() : null;
            if ($offline && ($publishedAt === null || $publishedAt->lt(Carbon::now('UTC')->subHours(48)))) {
                // Try on the next scheduler tick, then at most once an hour while lists are missing or stale.
                $event->everyMinute()->when(fn (CacheRepository $cache) => $cache->add('fof-anti-spam.blocklist-retry', true, 3600));

                return;
            }

            // Give each forum a stable download time, as core does for its weekly updates.
            $minute = crc32((string) resolve(Config::class)->url()) % (24 * 60);
            $event->dailyAt(sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60));
        })
        ->command(Console\PruneBlockedRegistrationsCommand::class)
        ->schedule(Console\PruneBlockedRegistrationsCommand::class, function (ScheduledEvent $event): void {
            $event->daily();
        }),

    (new Extend\Conditional())
        // The display name a spammer picks follows them onto every post they make.
        ->whenExtensionEnabled('flarum-nicknames', fn () => [
            (new Extend\Event())
                ->listen(UserSaving::class, Listener\CheckNicknameContent::class),
        ])
        ->whenExtensionEnabled('fof-user-bio', fn () => [
            (new Extend\Event())
                ->listen(UserSaving::class, Listener\CheckBioContent::class),
        ])
        // On-bio answers are shown beside every post their author makes.
        ->whenExtensionEnabled('fof-masquerade', fn () => [
            (new Extend\Event())
                ->listen('eloquent.saving: '.MasqueradeAnswer::class, Listener\CheckMasqueradeAnswerContent::class),
        ])
        // GDPR already exports the column and clears it on erasure, so it needs no data type of its own.
        ->whenExtensionEnabled('flarum-gdpr', fn () => [
            (new GdprUserData())
                ->addPiiKeysForSerialization('registration_ip'),
        ])
        ->whenExtensionEnabled('flarum-ai', fn () => [
            (new AiFeatures())
                ->systemFeature(ContentFilter\Detectors\AiDetector::FEATURE, 'fof-anti-spam.admin.ai.feature_label', 'fof-anti-spam.admin.ai.feature_description'),
            (new ContentFilterExtender())
                ->detector(ContentFilter\Detectors\AiDetector::class),
        ])
        ->whenExtensionEnabled('flarum-audit', fn () => [
            (new Audit())
                ->listen(MarkedUserAsSpammer::class, 'user.marked_as_spammer', fn (MarkedUserAsSpammer $e) => [
                    'user_id' => $e->user->id,
                ])
                ->listen(RegistrationWasBlocked::class, 'registration.blocked', fn (RegistrationWasBlocked $e) => [
                    'ip' => $e->blocked->ip,
                    'email' => $e->blocked->email,
                    'username' => $e->blocked->username,
                ])
                // flarum/flags logs post.flagged only for manual `user` flags — automated ones
                // are excluded there, as Approval's and Akismet's are — and it deletes its rows
                // on dismissal anyway. Recording our own keeps a count that survives both.
                ->listen(PostWasFlaggedAsSpam::class, 'post.flagged_as_spam', fn (PostWasFlaggedAsSpam $e) => [
                    'post_id' => $e->post->id,
                    'discussion_id' => $e->post->discussion_id,
                    'score' => $e->score,
                ]),
        ]),
];
