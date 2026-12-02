<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Tina4;

/**
 * A file under src/ failed to load during a STRICT discovery pass - the boot
 * pass outside debug (ADR-0112, tina4-python#336). The original error is the
 * previous exception; $failedFile names the file (Exception::$file is where
 * this error was thrown, as for any exception).
 */
class DiscoveryError extends \RuntimeException
{
    public function __construct(public readonly string $failedFile, \Throwable $error)
    {
        parent::__construct(
            "Refusing to start: {$failedFile} failed to load (" . get_class($error) . ': ' . $error->getMessage() . '). '
            . 'A production boot stops on a file that cannot load, so the app never serves without it. '
            . 'Fix the file, or set TINA4_STRICT_DISCOVER=false to serve without it (ADR-0112).',
            0,
            $error
        );
    }
}
