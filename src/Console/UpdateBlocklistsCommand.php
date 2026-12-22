<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Console;

use Flarum\Console\AbstractCommand;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\AntiSpam\Blocklist\BlocklistStore;
use FoF\AntiSpam\SfsMode;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\HttpFoundation\IpUtils;
use UnexpectedValueException;

class UpdateBlocklistsCommand extends AbstractCommand implements Isolatable
{
    private const string BASE_URL = 'https://www.stopforumspam.com/downloads/';

    private const string NETWORKS = 'toxic_ip_cidr';
    private const string DOMAINS = 'toxic_domains_whole_filtered_10000';
    private const string PARTIAL_DOMAINS = 'toxic_domains_partial';
    private const string USERNAMES = 'toxic_usernames_partial';

    private const int MAX_BYTES = 8 * 1024 * 1024;

    public function __construct(
        private SettingsRepositoryInterface $settings,
        private BlocklistStore $store,
        private Client $http,
        private LoggerInterface $log
    ) {
        parent::__construct();

        // Manual runs and both schedules must acquire the same publication lock.
        $this->getDefinition()->getOption('isolated')->setDefault(true);
    }

    protected function configure(): void
    {
        $this->setName('fof:anti-spam:update-blocklists')
            ->setDescription('Refresh the local StopForumSpam blocklists in offline mode.')
            ->addOption('if-needed', null, InputOption::VALUE_NONE, 'Skip the download if the shared blocklists are current.');
    }

    protected function fire(): int
    {
        if (SfsMode::current($this->settings) !== SfsMode::Offline) {
            $this->info('Offline mode is disabled. No blocklists downloaded.');

            return self::SUCCESS;
        }

        try {
            if ($this->input->getOption('if-needed') && ! $this->store->needsUpdate()) {
                $this->info('StopForumSpam blocklists are up to date.');

                return self::SUCCESS;
            }

            $this->store->replace([
                'networks' => $this->download(self::NETWORKS),
                'domains' => $this->download(self::DOMAINS),
                'partialDomains' => $this->download(self::PARTIAL_DOMAINS),
                'usernames' => $this->download(self::USERNAMES),
            ]);
        } catch (\Exception $e) {
            $this->log->warning('[FoF Anti Spam] Blocklist update failed: '.$e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('StopForumSpam blocklists updated.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function download(string $name): array
    {
        $response = $this->http->get(self::BASE_URL.$name.'.txt', [
            'allow_redirects' => false,
            // Keep the transfer limit effective while Guzzle buffers the response.
            'headers' => ['Accept-Encoding' => 'identity'],
            'decode_content' => false,
            'connect_timeout' => 5,
            'timeout' => 30,
            'progress' => static function (float $total, float $received): void {
                if (max($total, $received) > self::MAX_BYTES) {
                    throw new UnexpectedValueException('Blocklist exceeds 8 MiB.');
                }
            },
        ]);

        if ($response->getStatusCode() !== 200
            || ! Str::startsWith($response->getHeaderLine('Content-Type'), 'text/plain')
            || ! in_array(Str::lower($response->getHeaderLine('Content-Encoding')), ['', 'identity'], true)) {
            throw new UnexpectedValueException("Unexpected response for $name.");
        }

        $body = Utils::copyToString($response->getBody(), self::MAX_BYTES + 1);
        if (strlen($body) > self::MAX_BYTES) {
            throw new UnexpectedValueException('Blocklist exceeds 8 MiB.');
        }

        // Bound the number of array entries before splitting and compiling the list.
        $maxLines = $name === self::DOMAINS ? 200_000 : 20_000;
        $body = rtrim($body, "\r\n");
        if (substr_count($body, "\n") >= $maxLines) {
            throw new UnexpectedValueException("Too many lines in $name.");
        }

        if (! mb_check_encoding($body, 'UTF-8')) {
            throw new UnexpectedValueException("Invalid encoding in $name.");
        }

        $entries = [];
        foreach (explode("\n", $body) as $line) {
            $entry = Str::lower(trim($line));

            if ($entry === '' || Str::startsWith($entry, '#')) {
                continue;
            }

            $valid = match ($name) {
                self::NETWORKS => $this->validNetwork($entry),
                self::DOMAINS => Str::contains($entry, '.') && preg_match('/^[a-z0-9.+-]+$/D', $entry),
                self::PARTIAL_DOMAINS => preg_match('/^[a-z0-9.-]{3,}$/D', $entry),
                self::USERNAMES => Str::length($entry) >= 3 && ! preg_match('/[<>[:cntrl:]]/', $entry),
                default => false,
            };

            if (! $valid) {
                throw new UnexpectedValueException("Invalid entry in $name.");
            }

            $entries[] = $entry;
        }

        $entries = array_values(array_unique($entries));
        if (count($entries) < 10) {
            throw new UnexpectedValueException("Too few entries in $name.");
        }

        return $entries;
    }

    private function validNetwork(string $entry): bool
    {
        [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, '');

        return filter_var($ip, FILTER_VALIDATE_IP) && ctype_digit($prefix) && (int) $prefix > 0 && IpUtils::checkIp($ip, $entry);
    }
}
