<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;

/**
 * Closing the last native Firebird adapter really detaches the attachment.
 *
 * ext-interbase keeps the most recently opened link as its "default link", and
 * on php-firebird 5.x that hold made ibase_close($link) drop a reference
 * instead of closing. The attachment outlived every Tina4 holder, its compiled
 * statements kept their tables in use, and the next DDL on one of them from
 * another connection waited forever: the PHP suite hung at
 * FirebirdWriteVisibilityTest on Windows (ext-interbase 5.0.2). The probe here
 * is the server's own MON$ATTACHMENTS, read through a SEPARATE pdo_firebird
 * attachment, so it cannot be fooled by the link the test is about.
 *
 * NO MOCKS: a real Firebird server, both real drivers.
 */
final class FirebirdLinkReleaseTest extends TestCase
{
    private function baseUrl(): string
    {
        $url = getenv('TINA4_TEST_FIREBIRD_URL');
        if ($url === false || trim($url) === '') {
            $this->markTestSkipped('[needs:firebird] set TINA4_TEST_FIREBIRD_URL to run the live link-release test');
        }
        if (!function_exists('ibase_connect') && !function_exists('fbird_connect')) {
            $this->markTestSkipped('[needs:absent-ext=interbase] ext-interbase is not installed, so there is no native link to release');
        }
        if (!in_array('firebird', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('[needs:runtime=pdo_firebird] the probe reads MON$ATTACHMENTS through pdo_firebird');
        }

        return trim($url);
    }

    /** Attachments this php process holds, as the server sees them, excluding the probe's own. */
    private function myAttachments(string $base): int
    {
        $probe = Database::create($base . (str_contains($base, '?') ? '&' : '?') . 'driver=pdo');
        try {
            $row = $probe->fetchOne(
                'SELECT COUNT(*) AS N FROM MON$ATTACHMENTS'
                . ' WHERE MON$REMOTE_PID = ? AND MON$ATTACHMENT_ID <> CURRENT_CONNECTION',
                [getmypid()]
            );

            return (int)(array_change_key_case($row ?? [])['n'] ?? -1);
        } finally {
            $probe->close();
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testTheLastCloseDetachesTheNativeAttachment(): void
    {
        $base = $this->baseUrl();
        $native = $base . (str_contains($base, '?') ? '&' : '?') . 'driver=interbase';
        $before = $this->myAttachments($base);

        // Two holders of ONE shared link (identical arguments), each running a
        // statement, the second one parameterised.
        $first = Database::create($native);
        $first->fetchOne('SELECT 1 AS N FROM RDB$DATABASE');
        $second = Database::create($native);
        $second->fetchOne('SELECT 2 AS N FROM RDB$DATABASE WHERE 1 = ?', [1]);
        $this->assertSame($before + 1, $this->myAttachments($base), 'precondition: the two holders share one attachment');

        $second->close();
        $this->assertSame($before + 1, $this->myAttachments($base), 'a sibling still holds the link, so it must stay attached');

        $first->close();
        $this->assertSame($before, $this->myAttachments($base), 'the final close must detach the attachment');
    }
}
