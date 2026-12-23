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
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\AntiSpam\Api\BasicFieldData;
use FoF\AntiSpam\Api\SfsApiSettings;
use FoF\AntiSpam\Api\SfsClient;
use FoF\AntiSpam\Api\SfsLookupInterface;
use FoF\AntiSpam\Api\SfsResponse;
use FoF\AntiSpam\Blocklist\LocalSfsLookup;
use FoF\AntiSpam\Registration\Decision;
use FoF\AntiSpam\Registration\PolicyInterface;
use FoF\AntiSpam\Registration\RegistrationAttempt;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;

class StopForumSpam
{
    public function __construct(protected SettingsRepositoryInterface $settings, protected Dispatcher $bus, protected Container $container)
    {
    }

    /** Reporting requires online mode and an API key, even when registration checks are off. */
    public function canReport(): bool
    {
        return SfsMode::canReport($this->settings);
    }

    /** Offline mode checks local lists independently of the online lookup setting. */
    public function lookupEnabled(): bool
    {
        return $this->lookupClass($this->settings) !== null;
    }

    /** @return class-string<SfsLookupInterface>|null */
    private function lookupClass(SettingsRepositoryInterface $settings): ?string
    {
        return match (SfsMode::current($settings)) {
            SfsMode::Online => $settings->get('fof-anti-spam.sfs-lookup') ? SfsClient::class : null,
            SfsMode::Offline => LocalSfsLookup::class,
            SfsMode::Disabled => null,
        };
    }

    /**
     * @deprecated Misleading name — it never meant "StopForumSpam is switched on". Use canReport().
     */
    public function isEnabled(): bool
    {
        return $this->canReport();
    }

    /**
     * Apply registration policies when a request is provided, even if the lookup is disabled or fails.
     * Direct calls without a request use only the built-in checks.
     * Before returning true, record the blocked registration and dispatch RegistrationWasBlocked.
     */
    public function shouldPreventRegistration(
        ?string $ip,
        ?string $email,
        ?string $username,
        ?string $provider = null,
        ?array $providerData = null,
        ?ServerRequestInterface $request = null
    ): bool {
        $lookup = $this->lookupClass($this->settings);
        if ($lookup === SfsClient::class) {
            $lookup = $this->lookupClass($this->container->make(SfsApiSettings::class));
        }

        $response = $lookup === null ? null : $this->container->make($lookup)->check($ip, $email, $username);
        $reasons = $this->blockReasons($response);

        // Keep the original evidence for logging and reporting before policies see the response.
        $sfsData = $response === null ? '{}' : json_encode($response);
        $decision = $request === null ? Decision::defer() : $this->policyDecision(
            new RegistrationAttempt($request, $ip, $email, $username, $provider, $response)
        );

        if ($decision->blocks) {
            // A policy alone needs only the identity already recorded in separate columns.
            if ($reasons->isEmpty()) {
                $providerData = null;
            }

            $reasons->reasons[] = BlockReasons::POLICY;

            if ($decision->explanation !== null) {
                $reasons->context['policyExplanation'] = $decision->explanation;
            }
        }

        if ($decision->allows || $reasons->isEmpty()) {
            return false;
        }

        $this->recordBlock(
            ['ip' => $ip, 'email' => $email, 'username' => $username],
            $sfsData,
            $provider,
            $providerData,
            $reasons
        );

        return true;
    }

    private function policyDecision(RegistrationAttempt $attempt): Decision
    {
        $decision = Decision::defer();

        foreach ($this->container->tagged(PolicyInterface::class) as $policy) {
            $result = $policy->decide($attempt);

            if ($result->blocks) {
                return $result;
            }

            if ($result->allows) {
                $decision = $result;
            }
        }

        return $decision;
    }

    private function blockReasons(?SfsResponse $sfsResponse): BlockReasons
    {
        if (! $sfsResponse?->success) {
            return new BlockReasons();
        }

        // Get frequency threshold (combined total across all enabled fields)
        // Default to 5 if not set or invalid
        $requiredFrequency = (int) $this->settings->get('fof-anti-spam.frequency');
        if ($requiredFrequency <= 0) {
            $requiredFrequency = 5;
        }

        // Get confidence threshold (percentage: 0-100)
        // Default to 50.0 if not set or invalid
        $requiredConfidence = (float) $this->settings->get('fof-anti-spam.confidence');
        if ($requiredConfidence <= 0.0) {
            $requiredConfidence = 50.0;
        }
        // Initialize tracking variables for spam indicators
        $frequency = 0;      // Total reports across all enabled fields (cumulative)
        $confidence = 0.0;   // Highest confidence score across all fields (not cumulative)
        $blacklistedFields = [];
        $isTorExit = false;
        $maxListingAgeDays = (int) $this->settings->get('fof-anti-spam.maxListingAgeDays');

        /** @var array<string, \FoF\AntiSpam\Api\BasicFieldData|null> $fieldsToCheck */
        $fieldsToCheck = ['ip' => $sfsResponse->ip, 'email' => $sfsResponse->email, 'username' => $sfsResponse->username];

        // Check each enabled field and accumulate spam indicators
        foreach ($fieldsToCheck as $key => $value) {
            if ($value === null || ! (bool) $this->settings->get("fof-anti-spam.$key")) {
                continue;
            }

            if ($value->blacklisted) {
                $blacklistedFields[] = $key;
            }

            // A sighting from years ago says little about whoever is registering today. A
            // blacklisting is exempt: it describes a domain, username or network that only
            // ever exists to abuse, and StopForumSpam restamps those with the current time.
            if (! $value->blacklisted && $this->listingIsStale($value, $maxListingAgeDays)) {
                continue;
            }

            // Frequency: sum across fields (e.g., IP:50 + email:50 = total:100)
            $frequency += $value->frequency ?? 0;

            // Confidence: use max, not sum (if ANY field has high confidence, that's significant)
            $confidence = max($confidence, $value->confidence ?? 0.0);
        }

        // Check for Tor exit node if enabled and IP data exists
        if ($sfsResponse->ip !== null && (bool) $this->settings->get('fof-anti-spam.blockTorExitNodes')) {
            $isTorExit = $sfsResponse->ip->torexit ?? false;
        }

        // The ASN comes back on every lookup, including for addresses the database has never
        // seen, so it says something about traffic no amount of reporting would catch: almost
        // nobody browses a forum from a hosting provider's network.
        $isDeniedAsn = $sfsResponse->ip !== null && $this->asnIsDenied($sfsResponse->ip->asn);

        // Record what actually fired, while the thresholds that produced this decision
        // are still in scope. Reconstructing it later from the stored response would be
        // guesswork once an admin changes a threshold.
        $reasons = new BlockReasons();

        if ($blacklistedFields !== []) {
            $reasons->reasons[] = BlockReasons::BLACKLISTED;
            $reasons->context['blacklistedFields'] = $blacklistedFields;
        }

        if ($isTorExit) {
            $reasons->reasons[] = BlockReasons::TOR_EXIT;
        }

        if ($isDeniedAsn) {
            $reasons->reasons[] = BlockReasons::DENIED_ASN;
            $reasons->context['asn'] = $sfsResponse->ip?->asn;
        }

        if ($confidence >= $requiredConfidence) {
            $reasons->reasons[] = BlockReasons::CONFIDENCE;
            $reasons->context['confidence'] = $confidence;
            $reasons->context['confidenceThreshold'] = $requiredConfidence;
        }

        if ($frequency >= $requiredFrequency) {
            $reasons->reasons[] = BlockReasons::FREQUENCY;
            $reasons->context['frequency'] = $frequency;
            $reasons->context['frequencyThreshold'] = $requiredFrequency;
        }

        return $reasons;
    }

    /**
     * Whether a field was last reported longer ago than the admin is willing to act on.
     */
    private function listingIsStale(BasicFieldData $value, int $maxListingAgeDays): bool
    {
        if ($maxListingAgeDays <= 0 || $value->lastseen === null) {
            return false;
        }

        try {
            $lastSeen = Carbon::parse($value->lastseen);
        } catch (\Throwable $e) {
            // An unparseable date is not grounds to discard a listing.
            return false;
        }

        return $lastSeen->lt(Carbon::now()->subDays($maxListingAgeDays));
    }

    /**
     * Whether the address sits on an ASN the admin has denied.
     *
     * Accepts the two ways operators write them, `31272` and `AS31272`, separated by commas,
     * newlines or spaces.
     */
    private function asnIsDenied(?int $asn): bool
    {
        if ($asn === null) {
            return false;
        }

        $configured = (string) $this->settings->get('fof-anti-spam.blockedAsns');

        if (trim($configured) === '') {
            return false;
        }

        foreach (preg_split('/[\s,]+/', $configured) ?: [] as $entry) {
            $entry = ltrim(trim($entry), 'ASas');

            if ($entry === '' || ! ctype_digit($entry)) {
                continue;
            }

            if ((int) $entry === $asn) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record a refused registration and announce it, whichever check refused it.
     */
    public function recordBlock(array $data, string $sfsData, ?string $provider = null, ?array $providerData = null, ?BlockReasons $reasons = null): void
    {
        $ip = Arr::get($data, 'ip') ?? Model\BlockedRegistration::MISSING;
        $email = Arr::get($data, 'email') ?? Model\BlockedRegistration::MISSING;
        $username = Arr::get($data, 'username') ?? Model\BlockedRegistration::MISSING;

        // If there's a password in the provider data, we remove it from the data we send to the event.
        if ($providerData !== null) {
            Arr::pull($providerData, 'password');
        }

        $this->bus->dispatch(new Event\RegistrationWasBlocked(
            Model\BlockedRegistration::create(
                $ip,
                $email,
                $username,
                $sfsData,
                $provider,
                $providerData,
                $reasons
            )
        ));
    }
}
