<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Auth::needsRehash(): after checkPassword() accepts a password, a stored hash
 * that is not in the current pbkdf2_sha256$iterations$salt$hash form, or that
 * uses fewer iterations than new hashes, is replaced with hashPassword().
 * Real PBKDF2, no test doubles. Case names match tina4-python, tina4-ruby and
 * tina4-nodejs.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Auth;

class PasswordRehashTest extends TestCase
{
    public function testANewHashUsesTheDollarForm(): void
    {
        $hashed = Auth::hashPassword('secret12');
        $this->assertStringStartsWith('pbkdf2_sha256$260000$', $hashed);
        $this->assertStringNotContainsString(':', $hashed);
    }

    public function testACurrentHashNeedsNoRehash(): void
    {
        $this->assertFalse(Auth::needsRehash(Auth::hashPassword('secret12')));
    }

    public function testAHashWithFewerIterationsNeedsARehash(): void
    {
        $weaker = Auth::hashPassword('secret12', null, 1000);
        $this->assertTrue(Auth::checkPassword('secret12', $weaker));
        $this->assertTrue(Auth::needsRehash($weaker));
        $this->assertFalse(Auth::needsRehash($weaker, 1000));
    }

    public function testAHashThatIsNotInTheCurrentFormNeedsARehash(): void
    {
        $current = Auth::hashPassword('secret12');
        foreach ([str_replace('$', ':', $current), '', 'plain-text', 'md5$1$a$b',
                     'pbkdf2_sha256$x$salt$hash', 'pbkdf2_sha256$260000$$hash'] as $stored) {
            $this->assertTrue(Auth::needsRehash($stored), $stored);
        }
    }
}
