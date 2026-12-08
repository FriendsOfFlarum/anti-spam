<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\ContentFilter;

use Carbon\Carbon;
use Flarum\User\User;

/**
 * Who the content filter treats as new, and who it leaves alone.
 */
class MonitoredUsers
{
    /**
     * Each user's first public post time, once looked up. Static because every detector builds
     * its own instance, and a post is judged by several of them; weak so it goes with the user.
     *
     * Wrapped in an array: WeakMap's offsetExists() is isset(), so a bare null would never count
     * as looked up. Fine for a request's actor; a User object kept across several posts (an
     * import, a long-running job) keeps the answer it got first.
     *
     * @var \WeakMap<User, array{0: Carbon|null}>|null
     */
    private static ?\WeakMap $firstPostedAt = null;

    /**
     * @var \WeakMap<User, bool>|null
     */
    private static ?\WeakMap $restarted = null;

    public const int DEFAULT_DORMANT_DAYS = 180;

    public function __construct(
        protected ConfigurationManager $config
    ) {
    }

    /**
     * Administrators, and whoever can hide discussions — moderators on a default forum, though
     * the permission can be granted more widely than that. That is a proxy for trust rather than
     * a designation of it.
     */
    public function isExempt(User $user): bool
    {
        return $user->isAdmin() || $user->can('discussion.hide');
    }

    /**
     * Whether a user's content is checked: new accounts only — up to a post count or an age —
     * unless the admin has turned on monitoring for everyone. The exemption applies either way.
     */
    public function shouldMonitor(User $user): bool
    {
        if ($this->isExempt($user)) {
            return false;
        }

        // Always monitor guests (shouldn't post, but just in case)
        if ($user->isGuest()) {
            return true;
        }

        // An account that clears the window is examined again only when isNew() restarts it. A
        // member who posts harmlessly until through before starting is caught only by checking
        // everyone, and so is a thief who changes nothing that restarts it.
        if ($this->config->get('monitor_all_users')) {
            return true;
        }

        return $this->isNew($user);
    }

    /**
     * Whether an account is still inside the window: up to the post count, or up to the age.
     * Says nothing about the exemption or about monitoring everyone.
     *
     * The age runs from when the account's first public post was written, not from registration: an account that
     * sits unused would otherwise have used the age up before it ever posts, leaving only the
     * post count, which a few quick, harmless posts clear.
     *
     * The window starts again when an account changes its email address (or its password, when
     * monitor_after_password_change is on), or posts after monitor_dormant_days without a
     * public post: that is how a stolen account starts, and the account it is stolen from has
     * long since cleared the window.
     */
    public function isNew(User $user): bool
    {
        if ($user->comment_count <= $this->config->get('monitor_post_count')) {
            return true;
        }

        $hours = (int) $this->config->get('monitor_hours_old');

        // No post comes before registration, so an account still inside the age from joining is
        // inside it from its first post too, and the query can be skipped.
        if ($user->joined_at && $user->joined_at->diffInHours() <= $hours) {
            return true;
        }

        if ($this->restarted($user)) {
            return true;
        }

        // Every past post is more than 0 hours old, so there is nothing to look up.
        if ($hours <= 0) {
            return false;
        }

        $since = $this->firstPostedAt($user);

        return $since && $since->diffInHours() <= $hours;
    }

    protected function restarted(User $user): bool
    {
        self::$restarted ??= new \WeakMap();

        if (! self::$restarted->offsetExists($user)) {
            $changes = array_filter([
                $user->email_changed_at,
                $this->config->get('monitor_after_password_change') ? $user->password_changed_at : null,
            ]);

            // The window from a later change lies inside the one from an earlier change.
            self::$restarted[$user] = ($changes && $this->insideWindowSince($user, max($changes)))
                || $this->returnedRecently($user);
        }

        return self::$restarted[$user];
    }

    /**
     * Whether the account is inside the window counted from a change to its email address or
     * password: its posts since, and the hours since its first post after it, so waiting before
     * posting gains nothing.
     */
    protected function insideWindowSince(User $user, ?Carbon $changedAt): bool
    {
        if (! $changedAt) {
            return false;
        }

        $limit = (int) $this->config->get('monitor_post_count');
        $hours = (int) $this->config->get('monitor_hours_old');
        $since = $this->publicPosts($user)->where('created_at', '>=', $changedAt);

        // Past the post count once a post exists beyond it, without counting every one.
        if (! (clone $since)->offset($limit)->limit(1)->exists()) {
            return true;
        }

        $first = $since->oldest()->value('created_at');

        return $hours > 0 && $first && Carbon::parse($first)->diffInHours() <= $hours;
    }

    /**
     * Whether the account came back from a silence of monitor_dormant_days, and is still inside
     * the window counted from its first post back. A silence up to now makes the post about to
     * be written the first one back.
     */
    protected function returnedRecently(User $user): bool
    {
        $days = $this->config->get('monitor_dormant_days');
        // A blank number field in the admin panel saves an empty string, which is not 0.
        $days = $days === null || $days === '' ? self::DEFAULT_DORMANT_DAYS : (int) $days;

        if ($days <= 0) {
            return false;
        }

        $limit = (int) $this->config->get('monitor_post_count');
        $hours = (int) $this->config->get('monitor_hours_old');
        $silence = $days * 86400;
        $now = Carbon::now();

        // A silence before one of the last few posts leaves the account inside the post count.
        $newer = $now;
        $times = $this->publicPosts($user)->latest()->limit($limit + 1)->pluck('created_at');

        foreach ($times as $time) {
            $time = Carbon::parse($time);

            if ($time->diffInSeconds($newer, true) >= $silence) {
                return true;
            }

            $newer = $time;
        }

        // Past the post count since any return. Inside the age only if it came back within the
        // last hours, which means every post looked at above is within them too.
        if ($hours <= 0 || $times->count() <= $limit || $newer->diffInHours($now, true) > $hours) {
            return false;
        }

        $start = $now->copy()->subHours($hours);
        $previous = $this->publicPosts($user)->where('created_at', '<', $start)->latest()->value('created_at');

        if (! $previous) {
            return false;
        }

        $previous = Carbon::parse($previous);
        $inside = $this->publicPosts($user)->where('created_at', '>=', $start)->oldest();

        // Two posts inside the hours cannot be a silence apart, so only the first can be a return.
        if ($silence > $hours * 3600) {
            $first = $inside->value('created_at');

            return $first && $previous->diffInSeconds(Carbon::parse($first), true) >= $silence;
        }

        foreach ($inside->toBase()->select('created_at')->cursor() as $post) {
            $time = Carbon::parse($post->created_at);

            if ($previous->diffInSeconds($time, true) >= $silence) {
                return true;
            }

            $previous = $time;
        }

        return false;
    }

    /**
     * The posts comment_count counts, so the same posts decide every part of the window.
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Flarum\Post\Post>
     */
    protected function publicPosts(User $user): \Illuminate\Database\Eloquent\Builder
    {
        return $user->posts()->getQuery()
            ->where('type', 'comment')
            ->where('is_private', false);
    }

    protected function firstPostedAt(User $user): ?Carbon
    {
        self::$firstPostedAt ??= new \WeakMap();

        if (! self::$firstPostedAt->offsetExists($user)) {
            $first = $this->publicPosts($user)->oldest()->value('created_at');

            self::$firstPostedAt[$user] = [$first ? Carbon::parse($first) : null];
        }

        return self::$firstPostedAt[$user][0];
    }
}
