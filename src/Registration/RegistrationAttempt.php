<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Registration;

use FoF\AntiSpam\Api\SfsResponse;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The values FoF checks before validation, with OAuth email and username taking precedence.
 */
final readonly class RegistrationAttempt
{
    /**
     * @param ServerRequestInterface $request The raw users.create request. A provider can override submitted attributes.
     * @param SfsResponse|null $sfsResponse Null if the lookup was skipped. Check success and treat the results as read-only.
     */
    public function __construct(
        public ServerRequestInterface $request,
        public ?string $ip,
        public ?string $email,
        public ?string $username,
        public ?string $provider,
        public ?SfsResponse $sfsResponse
    ) {
    }
}
