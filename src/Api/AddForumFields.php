<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Api;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\AntiSpam\Access\DeletePermissions;
use FoF\AntiSpam\ContentFilter\FlagAccount;
use FoF\AntiSpam\Honeypot;
use FoF\AntiSpam\Search\BlockedRegistrationGambits;
use FoF\AntiSpam\StopForumSpam;

class AddForumFields
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected StopForumSpam $stopForumSpam,
        protected FlagAccount $flagAccount,
        protected Honeypot $honeypot,
        protected DeletePermissions $deletePermissions
    ) {
    }

    public function __invoke(): array
    {
        return [
            // Filter metadata for the blocked registrations list, so its search box can show
            // clickable examples and a help panel rather than expecting an admin to know the
            // syntax. Admin-only: the list lives in the admin panel, and the values name the
            // rules this forum blocks on. Mirrors flarum/audit's auditFilters attribute.
            Schema\Arr::make('fof-anti-spam.filters')
                ->visible(fn (mixed $resource, Context $context) => $context->getActor()->isAdmin())
                ->get(function (mixed $resource, Context $context) {
                    BlockedRegistrationGambits::registerDefaults();

                    return BlockedRegistrationGambits::$filters;
                }),

            // The timestamp the sign-up form sends back, signed, so the registration check can tell
            // how fast it came back. Everyone gets one: the form is filled in by guests.
            Schema\Str::make('fof-anti-spam.formToken')
                ->nullable()
                ->get(fn () => $this->honeypot->enabled() ? $this->honeypot->issue() : null),

            // Who raises automatic spam flags, by name, so the setting can be shown and chosen
            // without anyone knowing a user ID. Admin-only, like the setting itself.
            Schema\Arr::make('fof-anti-spam.flagAccount')
                ->visible(fn (mixed $resource, Context $context) => $context->getActor()->isAdmin())
                ->get(function () {
                    $chosen = $this->flagAccount->chosen();
                    $account = $chosen ?? $this->flagAccount->firstAdmin();

                    return [
                        'id' => $account ? (string) $account->id : null,
                        'displayName' => $account?->display_name,
                        'username' => $account?->username,
                        'avatarUrl' => $account?->avatar_url,
                        'isDefault' => $chosen === null,
                        'configuredMissing' => $chosen === null && $this->flagAccount->chosenId() !== null,
                        'chosenInCode' => $this->flagAccount->chosenInCode(),
                    ];
                }),

            Schema\Arr::make('fof-anti-spam')
                ->visible(function (mixed $resource, Context $context) {
                    return $context->getActor()->hasPermission('user.spamblock');
                })
                ->get(function (mixed $resource, Context $context) {
                    $quarantine = $this->settings->get('fof-anti-spam.actions.moveDiscussionsToTags');

                    return [
                        'default-options' => [
                            'deleteUser' => (bool) $this->settings->get('fof-anti-spam.actions.deleteUser'),
                            'deletePosts' => (bool) $this->settings->get('fof-anti-spam.actions.deletePosts'),
                            'deleteDiscussions' => (bool) $this->settings->get('fof-anti-spam.actions.deleteDiscussions'),
                            'spamQuarantine' => ($quarantine === null || $quarantine === '[]') ? false : $quarantine,
                            'reportToSfs' => (bool) $this->settings->get('fof-anti-spam.reportToStopForumSpam'),
                        ],
                        // Deleting the account is the user's own canDelete attribute.
                        'can' => [
                            'deleteDiscussions' => $this->deletePermissions->discussions($context->getActor()),
                            'deletePosts' => $this->deletePermissions->posts($context->getActor()),
                        ],
                        'stopforumspam' => [
                            // Reporting needs an API key; checking never did. They are reported
                            // separately so an admin can tell a quiet forum from a broken one.
                            'canReport' => $this->stopForumSpam->canReport(),
                            'lookupEnabled' => (bool) $this->settings->get('fof-anti-spam.sfs-lookup'),
                            'lookupFailedAt' => $this->settings->get(SfsClient::FAILURE_KEY),

                            // Kept for frontends written against the old payload.
                            'enabled' => $this->stopForumSpam->canReport(),
                        ]
                    ];
                }),
        ];
    }
}
