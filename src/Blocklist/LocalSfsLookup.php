<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Blocklist;

use FoF\AntiSpam\Api\SfsLookupInterface;
use FoF\AntiSpam\Api\SfsResponse;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Match IP ranges, email domains and username patterns locally.
 * If the lists are missing, return an unsuccessful response without contacting the API.
 */
class LocalSfsLookup implements SfsLookupInterface
{
    public function __construct(private BlocklistStore $store)
    {
    }

    public function check(?string $ip, ?string $email, ?string $username): SfsResponse
    {
        $lists = $this->store->read();

        if ($lists === null) {
            return new SfsResponse(['success' => false]);
        }

        $data = ['success' => true];

        if ($ip && IpUtils::checkIp($ip, $lists['networks'])) {
            $data['ip'] = ['blacklisted' => true];
        }

        if ($email && Str::contains($email, '@')) {
            $domain = Str::lower(Str::afterLast($email, '@'));

            if (isset($lists['domains'][$domain]) || Str::contains($domain, $lists['partialDomains'])) {
                $data['email'] = ['blacklisted' => true];
            }
        }

        if ($username && Str::contains(Str::lower($username), $lists['usernames'])) {
            $data['username'] = ['blacklisted' => true];
        }

        return new SfsResponse($data);
    }
}
