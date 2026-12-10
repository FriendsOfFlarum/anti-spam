<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Model;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\Post\Post;

/**
 * @property int         $id
 * @property int         $post_id
 * @property int         $discussion_id
 * @property int|null    $user_id       The author, kept after the post is deleted.
 * @property int         $rules_score
 * @property string|null $ai_verdict    One of the VERDICT_ constants; null when the AI wasn't asked.
 * @property int|null    $ai_confidence
 * @property Carbon|null $judged_at
 * @property bool        $held          Whether the post is hidden waiting for the AI's verdict.
 * @property bool        $moderated     Whether a moderator approved, hid or deleted it.
 * @property string|null $caught_by     One of the CAUGHT_BY_ constants.
 * @property Carbon|null $caught_at
 * @property string|null $outcome       One of the OUTCOME_ constants; null until a moderator acts.
 * @property Carbon|null $decided_at
 * @property Carbon      $created_at
 */
class PostCheck extends AbstractModel
{
    public const string VERDICT_PENDING = 'pending';

    public const string VERDICT_SPAM = 'spam';

    public const string VERDICT_CLEAN = 'clean';

    /**
     * Asked, but no usable answer came: a limit, an outage, or the hold ran out.
     */
    public const string VERDICT_UNANSWERED = 'unanswered';

    public const string CAUGHT_BY_RULES = 'rules';

    public const string CAUGHT_BY_AI = 'ai';

    public const string CAUGHT_BY_MEMBERS = 'members';

    /**
     * Held only for following a held post. Not counted as a catch on the dashboard: it says
     * nothing new about the account, but approving it releases the account.
     */
    public const string CAUGHT_BY_FOLLOW_UP = 'follow_up';

    /**
     * Hidden or deleted, or its author marked as a spammer.
     */
    public const string OUTCOME_CONFIRMED = 'confirmed';

    /**
     * Approved, or its flags dismissed.
     */
    public const string OUTCOME_OVERTURNED = 'overturned';

    public $table = 'anti_spam_post_checks';

    public $timestamps = false;

    public $casts = [
        'held' => 'boolean',
        'moderated' => 'boolean',
        'judged_at' => 'datetime',
        'caught_at' => 'datetime',
        'decided_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public static function forPost(int $postId, int $discussionId, ?int $userId = null): self
    {
        $check = static::query()->where('post_id', $postId)->first();

        if ($check === null) {
            $check = new static();
            $check->post_id = $postId;
            $check->discussion_id = $discussionId;
            $check->created_at = Carbon::now();
        }

        $check->user_id ??= $userId ?? Post::query()->whereKey($postId)->value('user_id');

        return $check;
    }

    public function markCaught(string $by): void
    {
        if ($this->caught_by === null) {
            $this->caught_by = $by;
            $this->caught_at = Carbon::now();
        }
    }
}
