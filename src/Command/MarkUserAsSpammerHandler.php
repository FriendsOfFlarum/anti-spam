<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Command;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\DispatchEventsTrait;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\AvatarUploader;
use Flarum\User\Event\AvatarDeleting;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\AntiSpam\Access\DeletePermissions;
use FoF\AntiSpam\Event\MarkedUserAsSpammer;
use FoF\AntiSpam\Job\ReportSpammerJob;
use FoF\AntiSpam\Listener\RecordModerationOutcomes;
use FoF\AntiSpam\SfsMode;
use FoF\Masquerade\Answer;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;

class MarkUserAsSpammerHandler
{
    use DispatchEventsTrait;

    /**
     * @var bool
     */
    private $deleteUser;

    /**
     * @var bool
     */
    private $deletePosts;

    /**
     * @var bool
     */
    private $deleteDiscussions;

    /**
     * @var bool
     */
    private $moveDiscussionsToQuarantine;

    /**
     * @var bool
     */
    private $reportToSfs;

    const settings_prefix = 'fof-anti-spam.actions.';

    public function __construct(
        public ExtensionManager $extensions,
        public Events $events,
        public SettingsRepositoryInterface $settings,
        public Queue $queue,
        public LoggerInterface $log,
        public AvatarUploader $avatars,
        public DeletePermissions $deletePermissions
    ) {
    }

    public function handle(MarkUserAsSpammer $command): User
    {
        $user = $command->user;
        $actor = $command->actor ?? new Guest();

        $this->parseOptions($command->options, $user, $actor);

        $this->reportToStopForumSpam($user);

        // Recorded for all of them at once, before the posts may be deleted, rather than as each
        // one is hidden or deleted.
        RecordModerationOutcomes::confirm($user);
        RecordModerationOutcomes::$paused = true;

        try {
            // Decided before the discussions are hidden, which can take their posts out of the
            // actor's sight.
            $deletablePosts = $this->deletePosts ? $this->deletablePostIds($user, $actor) : [];

            $this->handleDiscussions($user, $actor);
            $this->handlePosts($user, $actor, $deletablePosts);

            $this->moveUserDiscussionsToQuarantine($user);
        } finally {
            RecordModerationOutcomes::$paused = false;
        }

        $this->handleUser($user, $actor);

        $this->events->dispatch(
            new MarkedUserAsSpammer($user, $actor)
        );

        return $this->deleteUser ? new Guest() : $command->user->refresh();
    }

    /**
     * Runs before anything is changed, so a refused deletion leaves the user untouched.
     *
     * Whether discussions or posts may be deleted at all is judged from core's and flarum/tags'
     * permissions; a policy that grants deletion without one of those is only honoured per item.
     *
     * @throws PermissionDeniedException
     */
    protected function parseOptions(array $options, User $user, User $actor): void
    {
        $this->deleteUser = $this->permittedOption($options, 'deleteUser', $actor->can('delete', $user));
        $this->deletePosts = $this->permittedOption($options, 'deletePosts', $this->deletePermissions->posts($actor));
        $this->deleteDiscussions = $this->permittedOption($options, 'deleteDiscussions', $this->deletePermissions->discussions($actor));
        $this->moveDiscussionsToQuarantine = (bool) Arr::get($options, 'moveDiscussionsToQuarantine', $this->shouldMoveToQuarantineSetting());
        $this->reportToSfs = (bool) Arr::get($options, 'reportToSfs', $this->settings->get('fof-anti-spam.reportToStopForumSpam'));
    }

    /**
     * @throws PermissionDeniedException
     */
    protected function permittedOption(array $options, string $key, bool $permitted): bool
    {
        if (Arr::has($options, $key)) {
            $requested = (bool) Arr::get($options, $key);

            if ($requested && ! $permitted) {
                throw new PermissionDeniedException();
            }

            return $requested;
        }

        return $permitted && (bool) $this->settings->get(self::settings_prefix.$key);
    }

    protected function shouldMoveToQuarantineSetting(): bool
    {
        $value = $this->settings->get(self::settings_prefix.'moveDiscussionsToTags');

        return ($value === null || $value === '[]') ? false : true;
    }

    protected function flagsEnabled(): bool
    {
        return $this->extensions->isEnabled('flarum-flags');
    }

    protected function tagsEnabled(): bool
    {
        return $this->extensions->isEnabled('flarum-tags');
    }

    /**
     * Takes the defined actions on the User.
     *
     * @param User $user
     * @param User $actor
     * @return void
     */
    protected function handleUser(User $user, User $actor): void
    {
        // Run before the delete branch: a spam avatar is often the payload itself (a logo, a
        // QR code, a phone number), and core's user deletion drops the row without removing
        // the image files, so deleting the user alone would leave them orphaned on disk.
        $this->removeAvatar($user, $actor);

        if ($this->deleteUser) {
            // Direct deletion - events fire via Eloquent model
            $user->delete();

            return;
        }

        // Spammers often hide spam in their bio, which moderators easily miss. Clear it when
        // fof/user-bio is enabled (the bio column it adds to the users table).
        if ($this->extensions->isEnabled('fof-user-bio') && ! empty($user->bio)) {
            $user->bio = null;
            $user->save();
        }

        // Spammers can leave spam in custom profile fields. Clear their Masquerade answers.
        if ($this->extensions->isEnabled('fof-masquerade')) {
            Answer::query()
                ->where('user_id', $user->id)
                ->delete();
        }

        // A display name follows the account onto every post, and is often the payload itself.
        if ($this->extensions->isEnabled('flarum-nicknames') && ! empty($user->nickname)) {
            $user->nickname = null;
            $user->save();
        }

        if ($this->extensions->isEnabled('flarum-suspend')) {
            $this->suspend($user);
        }

        $user->refreshDiscussionCount();
        $user->refreshCommentCount();
    }

    /**
     * Removes the User's avatar, if they have one.
     *
     * This mirrors core's DeleteAvatarHandler — remove the files, dispatch AvatarDeleting,
     * save (releasing the AvatarChanged event raised by changeAvatarPath) — rather than
     * dispatching its DeleteAvatar command, because that handler asserts the actor can
     * 'edit' the user. Spamblock is gated on `user.spamblock`, a separate permission, and
     * the actor may be a Guest when the block comes from automated detection rather than a
     * moderator, so routing through the command would deny exactly those cases. Listeners
     * such as flarum/audit see the same events either way.
     *
     * @param User $user
     * @param User $actor
     * @return void
     */
    protected function removeAvatar(User $user, User $actor): void
    {
        // getRawOriginal, since the avatar_url accessor falls back to a generated URL for
        // users who never uploaded one.
        if ($user->getRawOriginal('avatar_url') === null) {
            return;
        }

        // remove() queues the file deletion until after the save, and raises AvatarChanged.
        $this->avatars->remove($user);

        $this->events->dispatch(
            new AvatarDeleting($user, $actor)
        );

        $user->save();

        $this->dispatchEventsFor($user, $actor);
    }

    /**
     * @return array<int, true> keyed by post ID
     */
    protected function deletablePostIds(User $user, User $actor): array
    {
        $ids = [];

        $user->posts()->chunkById(100, function ($posts) use ($actor, &$ids) {
            $with = $this->tagsEnabled() ? ['discussion.tags'] : ['discussion'];

            foreach ($this->deletableIds(Post::query(), $posts, $actor, $with) as $id) {
                $ids[$id] = true;
            }
        });

        return $ids;
    }

    /**
     * The IDs among $models the actor could delete through core's own endpoints, which look the
     * model up with whereVisibleTo() before asking its policy.
     *
     * The policies are asked about copies, so the relations they load never reach the event
     * listeners: flarum/tags adjusts the counts on the tag instances it is handed, and ones
     * loaded before earlier deletions in the chunk would save stale counts.
     *
     * @param Builder<Post>|Builder<Discussion> $query
     * @param EloquentCollection<int, Post>|EloquentCollection<int, Discussion> $models
     * @return array<int, int>
     */
    protected function deletableIds(Builder $query, EloquentCollection $models, User $actor, array $with): array
    {
        return $query
            ->whereVisibleTo($actor)
            ->whereKey($models->modelKeys())
            ->with($with)
            ->get()
            ->filter(fn ($model) => $actor->can('delete', $model))
            ->map(fn ($model) => (int) $model->getKey())
            ->all();
    }

    /**
     * @param array<int, true> $deletable keyed by post ID
     */
    protected function handlePosts(User $user, User $actor, array $deletable): void
    {
        $flagsEnabled = $this->flagsEnabled();
        $deletedFrom = collect();

        // One at a time, so the events fire for each and core and extensions (e.g. flarum/audit)
        // can react; delete() and hide() only raise() them until dispatchEventsFor() releases them.
        $user->posts()
            ->when(! $deletable, fn ($query) => $query->whereNull('hidden_at'))
            ->chunkById(100, function ($posts) use ($actor, $flagsEnabled, $deletedFrom, $deletable) {
                foreach ($posts as $post) {
                    /** @var Post $post */
                    if (isset($deletable[$post->id])) {
                        $deletedFrom->push($post->discussion_id);

                        $post->delete();
                        $this->dispatchEventsFor($post, $actor);

                        continue;
                    }

                    if ($post->hidden_at !== null) {
                        continue;
                    }

                    // Event posts like DiscussionTaggedPost can't be hidden.
                    if (method_exists($post, 'hide')) {
                        /** @var \Flarum\Post\CommentPost $post */
                        $post->hide($actor);
                        $post->save();
                        $this->dispatchEventsFor($post, $actor);
                    }

                    if ($flagsEnabled) {
                        $post->flags()->delete();
                    }
                }
            });

        // Deleting a discussion's last post sets its last_post_id to NULL through ON DELETE SET
        // NULL before core's DiscussionMetadataUpdater runs, so that updater's
        // `last_post_id == $post->id` guard never matches and the discussion is left without a
        // last post.
        $this->refreshSurvivingDiscussions($deletedFrom->unique()->filter()->values());
    }

    protected function handleDiscussions(User $user, User $actor): void
    {
        $with = $this->tagsEnabled() ? ['tags'] : [];

        // One at a time for the events, as with the posts.
        $user->discussions()
            ->when(! $this->deleteDiscussions, fn ($query) => $query->whereNull('hidden_at'))
            ->chunkById(100, function ($discussions) use ($actor, $with) {
                $deletable = $this->deleteDiscussions
                    ? array_flip($this->deletableIds(Discussion::query(), $discussions, $actor, $with))
                    : [];

                foreach ($discussions as $discussion) {
                    /** @var Discussion $discussion */
                    if (isset($deletable[$discussion->id])) {
                        $discussion->delete();
                    } elseif ($discussion->hidden_at === null) {
                        $discussion->hide($actor);
                        $discussion->save();
                    } else {
                        continue;
                    }

                    $this->dispatchEventsFor($discussion, $actor);
                }
            });
    }

    /**
     * Recompute last-post and counts for discussions that survived post deletion.
     *
     * @param \Illuminate\Support\Collection<int, int> $discussionIds
     */
    protected function refreshSurvivingDiscussions(Collection $discussionIds): void
    {
        if ($discussionIds->isEmpty()) {
            return;
        }

        Discussion::query()
            ->whereIn('id', $discussionIds)
            ->each(function (Discussion $discussion) {
                $discussion->refreshLastPost();
                $discussion->refreshCommentCount();
                $discussion->refreshParticipantCount();
                $discussion->save();
            });
    }

    /**
     * Saved directly rather than through the user resource, so flarum/suspend raises no Suspended
     * event: that would alert and email the spammer, and spammer addresses are throwaway enough
     * that the mail mostly bounces against the forum's sending reputation. The spamblock itself
     * is what gets audited.
     */
    protected function suspend(User $user): void
    {
        $until = Carbon::now()->addYears(20);

        // A short or lapsed suspension is replaced; a longer one is left alone.
        if ($user->suspended_until !== null && $user->suspended_until->greaterThanOrEqualTo($until)) {
            return;
        }

        $user->suspended_until = $until;
        $user->save();
    }

    protected function moveUserDiscussionsToQuarantine(User $user): void
    {
        // The setting outlives flarum/tags being disabled, and without it there is no tags
        // relationship to sync.
        if (! $this->moveDiscussionsToQuarantine || ! $this->tagsEnabled()) {
            return;
        }

        $discussions = $user->discussions;
        $quarantineTagsString = (string) $this->settings->get(self::settings_prefix.'moveDiscussionsToTags');

        $tags = json_decode($quarantineTagsString);

        if (! $tags || ! is_array($tags)) {
            return;
        }

        // Use Eloquent relationship sync which fires tag events
        foreach ($discussions as $discussion) {
            /** @phpstan-ignore-next-line - tags() relationship is added by flarum/tags extension */
            $discussion->tags()->sync($tags);
            $discussion->unsetRelation('tags');
        }
    }

    protected function reportToStopForumSpam(User $user): void
    {
        if (! $this->reportToSfs || ! SfsMode::canReport($this->settings)) {
            return;
        }

        // Prefer where they actually posted from; fall back to where they registered from, which
        // is the only address available for an account caught before it posted anything.
        $candidates = [
            $user->posts()->first()?->ip_address,
            /** @phpstan-ignore-next-line - registration_ip column is added by this extension's migration */
            $user->registration_ip,
        ];

        foreach ($candidates as $ip) {
            // Only report a valid public address. Never invent one: reporting the wrong address
            // gets an innocent party listed.
            if (filter_var($ip, FILTER_VALIDATE_IP, [FILTER_FLAG_NO_PRIV_RANGE])) {
                $this->queue->push(new ReportSpammerJob($user->username, $user->email, $ip));

                return;
            }
        }
    }
}
