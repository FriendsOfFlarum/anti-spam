<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\ContentFilter\Detectors;

use Carbon\Carbon;
use Flarum\Ai\Ai;
use Flarum\Ai\ContentFilter as ProviderContentFilter;
use Flarum\Ai\Exception\UnavailableException;
use Flarum\Ai\Features\FeatureCall;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\AntiSpam\Ai\SpamCheck;
use FoF\AntiSpam\ContentFilter\AbstractDetector;
use FoF\AntiSpam\ContentFilter\ConfigurationManager;
use FoF\AntiSpam\ContentFilter\ExpensiveDetector;
use FoF\AntiSpam\ContentFilter\SpamScore;
use FoF\AntiSpam\Model\PostCheck;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Responses\StructuredAgentResponse;

/**
 * Only ever adds to the score, so content that talks the model round gets no further than it
 * would without AI.
 */
class AiDetector extends AbstractDetector implements ExpensiveDetector
{
    public const string FEATURE = 'fof-anti-spam.content-check';

    public const int DEFAULT_SCORE = 50;

    public const int DEFAULT_HIDE_CONFIDENCE = 90;

    /**
     * Titles and profile fields are judged while they save, as are posts on the sync queue, so a
     * provider slower than this is treated as having no opinion.
     */
    private const int TIMEOUT_SECONDS = 10;

    /**
     * Enough to judge any real post by, without letting one post's length set the cost.
     */
    private const int MAX_TEXT_LENGTH = 6000;

    private const int REASON_LENGTH = 300;

    /**
     * The author's counts stop here, so a spam wave's accounts send alike prompts.
     */
    private const int MAX_AUTHOR_COUNT = 10;

    /**
     * Calls made as the forum skip flarum/ai's per-member limits, so without a cap of its own one
     * account editing in a loop could spend the feature's whole daily limit, turning the check
     * off for everyone else.
     */
    public const int CALLS_PER_ACCOUNT_PER_HOUR = 20;

    /**
     * A spam wave posts the same text from many new accounts, whose figures in the prompt are
     * mostly alike.
     */
    private const int VERDICT_CACHE_SECONDS = 3600;

    /**
     * While the provider is down or refusing calls, each check would otherwise wait the whole
     * timeout.
     */
    private const int OUTAGE_BACKOFF_SECONDS = 60;

    private const string OUTAGE_KEY = 'fof-anti-spam.ai.outage';

    public function __construct(
        ConfigurationManager $config,
        protected Ai $ai,
        protected SettingsRepositoryInterface $settings,
        protected Cache $cache
    ) {
        parent::__construct($config);
    }

    public function isEnabled(): bool
    {
        return parent::isEnabled() && $this->maxScore() > 0 && $this->call()->available();
    }

    public function analyze(string $content, User $user, array $context = []): SpamScore
    {
        // A post is judged after it is saved, by JudgePost, outside the transaction that saves it.
        if (($context['type'] ?? null) === 'post') {
            return new SpamScore();
        }

        $text = trim($content);

        if ($text === '' || ! $this->wouldJudge($user, $context)) {
            return new SpamScore();
        }

        $verdict = $this->judge($text, $user, $context);

        if ($verdict === null || ! $verdict['spam']) {
            return new SpamScore();
        }

        return new SpamScore(
            score: $this->scoreFor($verdict, $context),
            reasons: [self::reason($verdict)],
            metadata: [
                'detector' => 'ai',
                'confidence' => $verdict['confidence'],
            ],
            evidence: $verdict['reason'] === '' ? [] : [0 => $verdict['reason']]
        );
    }

    /**
     * Whether the model would be asked about this content: everything but the per-account cap,
     * which is only spent when it is.
     *
     * @param array<string, mixed> $context
     */
    public function wouldJudge(User $user, array $context): bool
    {
        if (! $this->shouldCheck($user, $context) || ! $this->couldChangeOutcome($context) || ! $this->isEnabled()) {
            return false;
        }

        // A post this extension holds makes its new discussion private, and is judged all the same.
        $private = ! ($context['own_hold'] ?? false) && $this->discussion($context)?->is_private;

        return ! $private && ! $this->cache->has(self::OUTAGE_KEY);
    }

    /**
     * The model's verdict, or null when there is none to be had. Call wouldJudge() first.
     *
     * @param array<string, mixed> $context
     * @return array{spam: bool, confidence: int, reason: string}|null
     */
    public function judge(string $text, User $user, array $context): ?array
    {
        $prompt = $this->prompt($text, $context, $this->discussion($context), $user);
        $cacheKey = 'fof-anti-spam.ai.verdict.'.hash('sha256', $prompt);
        $verdict = $this->cache->get($cacheKey);

        if (is_array($verdict)) {
            return $verdict;
        }

        if ($this->cache->has(self::OUTAGE_KEY) || ! $this->withinAccountCap($user)) {
            return null;
        }

        $verdict = $this->ask($prompt);

        if ($verdict !== null) {
            $this->cache->put($cacheKey, $verdict, self::VERDICT_CACHE_SECONDS);
        }

        return $verdict;
    }

    /**
     * @param array{spam: bool, confidence: int, reason: string} $verdict
     */
    public static function reason(array $verdict): string
    {
        return "Judged spam by AI ({$verdict['confidence']}% sure)";
    }

    /**
     * @return array{spam: bool, confidence: int, reason: string}|null
     */
    protected function ask(string $prompt): ?array
    {
        try {
            $response = $this->call()->prompt(new SpamCheck(), $prompt, timeout: self::TIMEOUT_SECONDS);
        } catch (UnavailableException) {
            // A limit is used up, or the feature was turned off while this request ran.
            return null;
        } catch (FailoverableException $e) {
            // Not an error about this content, which a member could otherwise cause on purpose
            // to turn the check off for everyone.
            $this->cache->put(self::OUTAGE_KEY, true, self::OUTAGE_BACKOFF_SECONDS);

            throw $e;
        }

        if (! $response instanceof StructuredAgentResponse || ProviderContentFilter::applied($response)) {
            return null;
        }

        $verdict = $response->toArray();

        // Not every gateway holds the model to the schema, and a sure enough verdict hides content.
        if (! is_bool($verdict['spam'] ?? null) || ! is_numeric($verdict['confidence'] ?? null) || ! is_string($verdict['reason'] ?? null)
            || $verdict['confidence'] < 0 || $verdict['confidence'] > 100) {
            return null;
        }

        return [
            'spam' => $verdict['spam'],
            'confidence' => (int) $verdict['confidence'],
            'reason' => $this->oneLine($verdict['reason']),
        ];
    }

    protected function call(): FeatureCall
    {
        return $this->ai->feature(self::FEATURE)->asSystem();
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function shouldCheck(User $user, array $context): bool
    {
        $type = $context['type'] ?? null;

        // Guests, and accounts still signing up, have no ID to cap their calls by.
        if (! $user->exists) {
            return false;
        }

        if ($type === 'profile') {
            if (($context['field'] ?? null) === 'username') {
                return false;
            }
        } elseif ($type !== 'post' && $type !== 'discussion_title') {
            return false;
        }

        return $this->shouldMonitorUser($user);
    }

    /**
     * Whether this score could carry the content across a threshold whose action is on. A
     * profile field is never flagged, only refused at the spam threshold.
     *
     * @param array<string, mixed> $context
     */
    protected function couldChangeOutcome(array $context): bool
    {
        $soFar = (int) ($context['score_so_far'] ?? 0);
        $thresholds = [];

        // A published post is never hidden on the AI's word after the fact, only flagged.
        if ($this->config->get('auto_unapprove') && ($context['can_hide'] ?? true)) {
            $thresholds[] = (int) $this->config->get('spam_threshold');
        }

        if (($context['type'] ?? null) !== 'profile' && $this->config->get('auto_flag')) {
            $thresholds[] = (int) $this->config->get('flag_threshold');
        }

        foreach ($thresholds as $threshold) {
            if ($soFar < $threshold && $soFar + $this->maxScore($context) >= $threshold) {
                return true;
            }
        }

        return false;
    }

    protected function withinAccountCap(User $user): bool
    {
        $key = 'fof-anti-spam.ai.calls.'.$user->id;

        $this->cache->add($key, 0, 3600);

        return (int) $this->cache->increment($key) <= self::CALLS_PER_ACCOUNT_PER_HOUR;
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function discussion(array $context): ?Discussion
    {
        $id = $context['discussion_id'] ?? null;

        return is_numeric($id) ? Discussion::query()->find((int) $id) : null;
    }

    /**
     * JSON, so nothing the account wrote can pass for part of the prompt around it.
     *
     * @param array<string, mixed> $context
     */
    protected function prompt(string $text, array $context, ?Discussion $discussion, User $user): string
    {
        $payload = [
            'forum' => array_filter([
                'title' => $this->settings->get('forum_title'),
                'description' => $this->settings->get('forum_description'),
            ]),
            'moderator_language' => $this->settings->get('default_locale') ?: 'en',
            'kind' => $this->kind($context),
            'author' => $this->author($this->authorOf($user, $context), $context['post_id'] ?? null),
        ];

        if (($context['type'] ?? null) === 'post' && $discussion !== null) {
            if ($context['opening_post'] ?? false) {
                $payload['kind'] = 'new discussion';
                $payload['title'] = $discussion->title;
            } else {
                $payload['discussion_title'] = $discussion->title;
            }
        }

        $payload['text'] = mb_strlen($text) > self::MAX_TEXT_LENGTH ? mb_substr($text, 0, self::MAX_TEXT_LENGTH).'…' : $text;

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * What the forum knows of the account, in bands and small counts: enough to tell a new account
     * posting in bulk from a member, without anything that identifies it.
     *
     * @return array{account_age: string, posts_in_last_hour: int, earlier_posts_caught_as_spam: int}
     */
    protected function author(User $user, mixed $postId): array
    {
        $joined = $user->joined_at;
        $hours = $joined === null ? null : $joined->diffInHours(Carbon::now(), true);

        $age = match (true) {
            $hours === null => 'unknown',
            $hours < 1 => 'under an hour',
            $hours < 24 => 'under a day',
            $hours < 24 * 7 => 'under a week',
            $hours < 24 * 30 => 'under a month',
            $hours < 24 * 365 => 'under a year',
            default => 'over a year',
        };

        $recent = $this->countUpToCap(Post::query()
            ->where('user_id', $user->id)
            ->where('type', 'comment')
            ->whereNotExists($this->privateDiscussion('posts.discussion_id'))
            ->where('created_at', '>=', Carbon::now()->subHour())
            ->select('id')
            ->toBase());

        // Not members' reports, nor the model's own verdicts until a moderator confirms them: other
        // members could steer either. Catches a moderator overturned were mistakes.
        $caught = $this->countUpToCap(PostCheck::query()
            ->where('anti_spam_post_checks.user_id', $user->id)
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query
                    ->where('anti_spam_post_checks.caught_by', PostCheck::CAUGHT_BY_RULES)
                    ->where(fn ($query) => $query->whereNull('anti_spam_post_checks.outcome')->orWhere('anti_spam_post_checks.outcome', '!=', PostCheck::OUTCOME_OVERTURNED)))
                ->orWhere(fn ($query) => $query
                    ->where('anti_spam_post_checks.caught_by', PostCheck::CAUGHT_BY_AI)
                    ->where('anti_spam_post_checks.outcome', PostCheck::OUTCOME_CONFIRMED)))
            ->whereNotExists($this->privateDiscussion('anti_spam_post_checks.discussion_id'))
            ->when(is_numeric($postId), fn ($query) => $query->where('anti_spam_post_checks.post_id', '!=', (int) $postId))
            ->select('anti_spam_post_checks.id')
            ->toBase());

        return [
            'account_age' => $age,
            'posts_in_last_hour' => $recent,
            'earlier_posts_caught_as_spam' => $caught,
        ];
    }

    /**
     * Someone allowed to edit others' posts may be the one sending it.
     *
     * @param array<string, mixed> $context
     */
    protected function authorOf(User $user, array $context): User
    {
        $authorId = $context['author_id'] ?? null;

        if (! is_numeric($authorId) || (int) $authorId === $user->id) {
            return $user;
        }

        return User::query()->find((int) $authorId) ?? $user;
    }

    protected function countUpToCap(QueryBuilder $query): int
    {
        return $query->newQuery()->fromSub($query->limit(self::MAX_AUTHOR_COUNT), 'capped')->count();
    }

    /**
     * Private discussions are never sent, so neither are counts that include them. One held for
     * approval is private too, but only until a moderator decides, and holding is what's counted.
     */
    protected function privateDiscussion(string $column): \Closure
    {
        return fn (QueryBuilder $query) => $query->selectRaw('1')
            ->from('discussions')
            ->whereColumn('discussions.id', $column)
            ->where('discussions.is_private', true)
            ->where('discussions.is_approved', true);
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function kind(array $context): string
    {
        return match ($context['type'] ?? null) {
            'post' => 'post',
            'discussion_title' => 'discussion title',
            default => match ($context['field'] ?? null) {
                'nickname' => 'display name',
                'bio' => 'profile bio',
                default => 'profile field',
            },
        };
    }

    /**
     * A flag shows one reason per line, and the model's reason must not be able to start one.
     */
    protected function oneLine(string $reason): string
    {
        $reason = trim(preg_replace('/[\p{Z}\p{Cc}]+/u', ' ', mb_scrub($reason, 'UTF-8')) ?? '');

        return mb_strlen($reason) > self::REASON_LENGTH ? mb_substr($reason, 0, self::REASON_LENGTH).'…' : $reason;
    }

    /**
     * A blank field in the admin panel saves an empty string, which means the default.
     */
    public function score(): int
    {
        $value = $this->config->get('ai_score');

        return $value === null || $value === '' ? self::DEFAULT_SCORE : (int) $value;
    }

    /**
     * @param array{spam: bool, confidence: int, reason: string} $verdict
     * @param array<string, mixed> $context
     */
    public function scoreFor(array $verdict, array $context): int
    {
        if (! $verdict['spam']) {
            return 0;
        }

        $sure = $this->hideConfidence();

        return $sure > 0 && $verdict['confidence'] >= $sure ? $this->maxScore($context) : $this->plainScore($context);
    }

    /**
     * The most any verdict on this content can add. A score of 0 turns the check off, however
     * sure the model is.
     *
     * @param array<string, mixed> $context
     */
    public function maxScore(array $context = ['type' => 'post']): int
    {
        $score = $this->score();

        if ($score <= 0 || $this->hideConfidence() <= 0 || ! $this->mayEscalate($context)) {
            return $this->plainScore($context);
        }

        return max($score, (int) $this->config->get('spam_threshold'));
    }

    /**
     * The score, kept below the spam threshold where another member wrote part of what the model
     * reads: a reply is sent with its discussion's title, and a renamed title hides other members'
     * replies with it. There the AI alone only ever flags.
     *
     * @param array<string, mixed> $context
     */
    protected function plainScore(array $context): int
    {
        $score = $this->score();
        $type = $context['type'] ?? null;

        if ($type === 'discussion_title' || ($type === 'post' && ! $this->mayEscalate($context))) {
            return min($score, max(0, (int) $this->config->get('spam_threshold') - 1));
        }

        return $score;
    }

    /**
     * Whether a sure verdict may count for the spam threshold. Not on a profile field, saved while
     * the member waits, nor where another member wrote part of the prompt.
     *
     * @param array<string, mixed> $context
     */
    protected function mayEscalate(array $context): bool
    {
        if (($context['type'] ?? null) !== 'post') {
            return false;
        }

        // Without a discussion yet, the post opens one.
        if (! isset($context['discussion_id'])) {
            return true;
        }

        $authorId = $context['author_id'] ?? null;
        $startedBy = $this->discussion($context)?->user_id;

        return $authorId !== null && $startedBy !== null && (int) $startedBy === (int) $authorId;
    }

    protected function hideConfidence(): int
    {
        $value = $this->config->get('ai_hide_confidence');

        return $value === null || $value === '' ? self::DEFAULT_HIDE_CONFIDENCE : (int) $value;
    }

    public function getName(): string
    {
        return 'AI Spam Check';
    }

    public function getDescription(): string
    {
        return 'Asks an AI model whether content from a monitored account is spam';
    }
}
