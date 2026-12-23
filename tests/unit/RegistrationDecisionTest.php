<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Tests\unit;

use FoF\AntiSpam\Registration\Decision;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RegistrationDecisionTest extends TestCase
{
    #[Test]
    public function a_blank_explanation_is_omitted()
    {
        $this->assertNull(Decision::block(" \n\t")->explanation);
        $this->assertSame('0', Decision::block('0')->explanation);
    }

    #[Test]
    public function the_explanation_fits_on_one_line_and_preserves_complete_characters()
    {
        $this->assertSame('Local rule', Decision::block("  Local\nrule  ")->explanation);
        $this->assertSame(str_repeat('ü', 300), Decision::block(str_repeat('ü', 301))->explanation);
    }
}
