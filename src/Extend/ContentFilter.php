<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use FoF\AntiSpam\ContentFilter\Analyzer;
use FoF\AntiSpam\ContentFilter\ConfigurationManager;
use FoF\AntiSpam\ContentFilter\DetectorInterface;
use FoF\AntiSpam\ContentFilter\HeldEmailDomains;
use Illuminate\Contracts\Container\Container;

/**
 * Fluent API for configuring content filtering via extend.php.
 *
 * Example usage:
 * ```php
 * (new ContentFilter())
 *     ->monitorAllUsers()
 *     ->monitorUsersUpToPostCount(5)
 *     ->monitorUsersUpToHoursOld(24)
 *     ->monitorUsersReturningAfterDays(180)
 *     ->monitorUsersAfterPasswordChange()
 *     ->allowDomain('youtube.com')
 *     ->blockPhoneNumbers(true)
 *     ->spamScoreThreshold(70)
 * ```
 */
class ContentFilter implements ExtenderInterface
{
    /**
     * @var array<string, mixed>
     */
    private array $config = [];

    /**
     * @var array<class-string<DetectorInterface>>
     */
    private array $detectors = [];

    /**
     * Monitor every user's posts, not only those of new accounts.
     *
     * Administrators and anyone who can hide discussions stay exempt. This supersedes the
     * post-count and account-age windows, which an account clears until something restarts
     * them: see MonitoredUsers::isNew().
     */
    public function monitorAllUsers(bool $monitor = true): self
    {
        $this->config['monitor_all_users'] = $monitor;

        return $this;
    }

    /**
     * Monitor users up to their first N public posts. An account leaves the window only once it
     * is past both this and monitorUsersUpToHoursOld().
     */
    public function monitorUsersUpToPostCount(int $count): self
    {
        $this->config['monitor_post_count'] = $count;

        return $this;
    }

    /**
     * Monitor users up to N hours after they wrote their first post that is now public (not after
     * registration, so an account left unused before posting gains nothing). An account leaves
     * the window only once it is past both this and monitorUsersUpToPostCount().
     */
    public function monitorUsersUpToHoursOld(int $hours): self
    {
        $this->config['monitor_hours_old'] = $hours;

        return $this;
    }

    /**
     * Monitor an account again, as if new, when it posts after N days without a public post: the
     * post count and hours start again from its first post back. 0 turns it off.
     */
    public function monitorUsersReturningAfterDays(int $days): self
    {
        $this->config['monitor_dormant_days'] = $days;

        return $this;
    }

    /**
     * Monitor an account again, as if new, after its password changes: the post count and hours
     * start again from its first post after the change.
     */
    public function monitorUsersAfterPasswordChange(bool $monitor = true): self
    {
        $this->config['monitor_after_password_change'] = $monitor;

        return $this;
    }

    /**
     * Add a single allowed domain for URLs.
     */
    public function allowDomain(string $domain): self
    {
        if (! isset($this->config['allowed_domains'])) {
            $this->config['allowed_domains'] = [];
        }

        $this->config['allowed_domains'][] = $this->normalizeDomain($domain);

        return $this;
    }

    /**
     * Add multiple allowed domains for URLs.
     *
     * @param array<string> $domains
     */
    public function allowDomains(array $domains): self
    {
        foreach ($domains as $domain) {
            $this->allowDomain($domain);
        }

        return $this;
    }

    /**
     * Hold every post from a new account for approval when its email address is on one of
     * these domains (or a subdomain of one). "New" is the monitoring window set by
     * monitorUsersUpToPostCount() and monitorUsersUpToHoursOld(), with the restarts
     * MonitoredUsers::isNew() lists; monitorAllUsers() does not extend it. Added to any domains listed in the admin panel.
     *
     * @param array<string> $domains
     */
    public function holdPostsFromEmailDomains(array $domains): self
    {
        $this->config['held_email_domains'] = array_values(array_filter(array_merge(
            $this->config['held_email_domains'] ?? [],
            array_map(fn (string $domain) => HeldEmailDomains::normalize($domain), $domains)
        )));

        return $this;
    }

    /**
     * Add a custom domain validation callback.
     *
     * @param callable $callback Receives (\Psr\Http\Message\UriInterface $uri, \Flarum\User\User $user): bool
     */
    public function allowDomainCallback(callable $callback): self
    {
        if (! isset($this->config['domain_callbacks'])) {
            $this->config['domain_callbacks'] = [];
        }

        $this->config['domain_callbacks'][] = $callback;

        return $this;
    }

    /**
     * Add a regex pattern to block (with optional description).
     */
    public function blockPattern(string $pattern, ?string $description = null): self
    {
        if (! isset($this->config['block_patterns'])) {
            $this->config['block_patterns'] = [];
        }

        $this->config['block_patterns'][] = [
            'pattern' => $pattern,
            'description' => $description,
        ];

        return $this;
    }

    /**
     * Add multiple patterns to block.
     *
     * @param array<string|array{pattern: string, description?: string}> $patterns
     */
    public function blockPatterns(array $patterns): self
    {
        foreach ($patterns as $pattern) {
            if (is_array($pattern)) {
                $this->blockPattern($pattern['pattern'], $pattern['description'] ?? null);
            } else {
                $this->blockPattern($pattern);
            }
        }

        return $this;
    }

    /**
     * Enable/disable phone number detection.
     */
    public function blockPhoneNumbers(bool $enabled = true): self
    {
        $this->config['detect_phones'] = $enabled;

        return $this;
    }

    /**
     * Enable/disable detection of phone numbers in local format (`0811-2506-6288`), without a
     * `+` or `00` country prefix. Needs phone number detection on.
     */
    public function blockLocalPhoneNumbers(bool $enabled = true): self
    {
        $this->config['detect_local_phones'] = $enabled;

        return $this;
    }

    /**
     * Hold a monitored account's posts once it has made this many within the given minutes.
     * A count of 0 turns the limit off.
     */
    public function limitNewAccountPosts(int $posts, int $minutes): self
    {
        $this->config['burst_post_count'] = $posts;
        $this->config['burst_minutes'] = $minutes;

        return $this;
    }

    /**
     * Enable/disable detection of a monitored account posting the same thing again.
     */
    public function blockRepeatedPosts(bool $enabled = true): self
    {
        $this->config['detect_repeats'] = $enabled;

        return $this;
    }

    /**
     * Enable/disable holding a new account's posts while an earlier one is held as spam.
     */
    public function holdPostsAfterCatch(bool $enabled = true): self
    {
        $this->config['hold_after_catch'] = $enabled;

        return $this;
    }

    /**
     * Enable/disable email address detection in post content.
     */
    public function blockEmailAddresses(bool $enabled = true): self
    {
        $this->config['detect_emails'] = $enabled;

        return $this;
    }

    /**
     * Enable/disable URL detection.
     */
    public function blockUrls(bool $enabled = true): self
    {
        $this->config['detect_urls'] = $enabled;

        return $this;
    }

    /**
     * Set spam score threshold for auto-unapproval (0-100).
     */
    public function spamScoreThreshold(int $threshold): self
    {
        $this->config['spam_threshold'] = max(0, min(100, $threshold));

        return $this;
    }

    /**
     * Set spam score threshold for flagging only (0-100).
     */
    public function flagScoreThreshold(int $threshold): self
    {
        $this->config['flag_threshold'] = max(0, min(100, $threshold));

        return $this;
    }

    /**
     * Enable/disable automatic content unapproval.
     */
    public function enableAutoUnapprove(bool $enabled = true): self
    {
        $this->config['auto_unapprove'] = $enabled;

        return $this;
    }

    /**
     * Enable/disable automatic flag creation.
     */
    public function enableAutoFlag(bool $enabled = true): self
    {
        $this->config['auto_flag'] = $enabled;

        return $this;
    }

    /**
     * Set which user ID should be assigned as moderator for auto-created flags.
     */
    public function assignFlagsToModerator(int $userId): self
    {
        $this->config['flag_moderator_id'] = $userId;

        return $this;
    }

    /**
     * Disable a specific detector class.
     *
     * @param class-string $detectorClass
     */
    public function disableDetector(string $detectorClass): self
    {
        if (! isset($this->config['disabled_detectors'])) {
            $this->config['disabled_detectors'] = [];
        }

        $this->config['disabled_detectors'][] = $detectorClass;

        return $this;
    }

    /**
     * Add a detector of your own. Its score is added to the others'. Ordinary detectors run in
     * the order they were added, then every ExpensiveDetector. It is run for everyone the listeners check, established members included: call
     * AbstractDetector::shouldMonitorUser() to keep to the monitoring window. Extending
     * AbstractDetector also lets disableDetector() turn it off.
     *
     * @param class-string<DetectorInterface> $detectorClass Resolved from the container.
     */
    public function detector(string $detectorClass): self
    {
        $this->detectors[] = $detectorClass;

        return $this;
    }

    /**
     * Enable content filtering (can be disabled entirely).
     */
    public function enabled(bool $enabled = true): self
    {
        $this->config['enabled'] = $enabled;

        return $this;
    }

    /**
     * Normalize domain by removing protocol and path.
     */
    private function normalizeDomain(string $domain): string
    {
        return ConfigurationManager::normalizeDomain($domain);
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        // The configuration replaces any set before it, so an extender that only adds detectors
        // must leave it alone.
        if ($this->config !== []) {
            $container->extend(ConfigurationManager::class, function ($manager, $container) {
                if (! $manager) {
                    $manager = $container->make(ConfigurationManager::class);
                }

                $manager->setCodeConfig($this->config);

                return $manager;
            });
        }

        foreach ($this->detectors as $detectorClass) {
            $container->extend(Analyzer::class, fn (Analyzer $analyzer, Container $container) => $analyzer->addDetector($container->make($detectorClass)));
        }
    }
}
