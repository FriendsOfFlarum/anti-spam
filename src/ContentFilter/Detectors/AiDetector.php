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

use Flarum\Ai\Ai;
use Flarum\Ai\ContentFilter as ProviderContentFilter;
use Flarum\Ai\Exception\UnavailableException;
use Flarum\Ai\Features\FeatureCall;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\AntiSpam\Ai\SpamCheck;
use FoF\AntiSpam\ContentFilter\AbstractDetector;
use FoF\AntiSpam\ContentFilter\ConfigurationManager;
use FoF\AntiSpam\ContentFilter\ExpensiveDetector;
use FoF\AntiSpam\ContentFilter\SpamScore;
use Illuminate\Contracts\Cache\Repository as Cache;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Responses\StructuredAgentResponse;

/**
 * Only ever adds to the score, so content that talks the model round gets no further than it
 * would without AI.
 */
class AiDetector extends AbstractDetector implements ExpensiveDetector
{
    public const string FEATURE = 'fof-anti-spam.content-check';

    public const int DEFAULT_SCORE = 30;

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
     * Calls made as the forum skip flarum/ai's per-member limits, so without a cap of its own one
     * account editing in a loop could spend the feature's whole daily limit, turning the check
     * off for everyone else.
     */
    public const int CALLS_PER_ACCOUNT_PER_HOUR = 20;

    /**
     * A spam wave posts the same text from many accounts.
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
        return parent::isEnabled() && $this->score() > 0 && $this->call()->available();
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
            score: $this->score(),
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
        $prompt = $this->prompt($text, $context, $this->discussion($context));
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

        // Not every gateway holds the model to the schema.
        if (! is_bool($verdict['spam'] ?? null) || ! is_numeric($verdict['confidence'] ?? null) || ! is_string($verdict['reason'] ?? null)) {
            return null;
        }

        return [
            'spam' => $verdict['spam'],
            'confidence' => max(0, min(100, (int) $verdict['confidence'])),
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
            if ($soFar < $threshold && $soFar + $this->score() >= $threshold) {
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
    protected function prompt(string $text, array $context, ?Discussion $discussion): string
    {
        $payload = [
            'forum' => array_filter([
                'title' => $this->settings->get('forum_title'),
                'description' => $this->settings->get('forum_description'),
            ]),
            'moderator_language' => $this->settings->get('default_locale') ?: 'en',
            'kind' => $this->kind($context),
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

    public function getName(): string
    {
        return 'AI Spam Check';
    }

    public function getDescription(): string
    {
        return 'Asks an AI model whether content from a monitored account is spam';
    }
}
