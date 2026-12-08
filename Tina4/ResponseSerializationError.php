<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4;

/**
 * A value JSON cannot represent (ADR-0050): NaN or an infinity, an integer
 * outside +/-(2^53-1), a cycle, text that is not UTF-8, or an unsupported
 * object. Raised before the response changes; dispatch turns it into the
 * production 500. The message names the type and the path, never the value.
 */
final class ResponseSerializationError extends \RuntimeException
{
    /**
     * @param string $reason   What is wrong, without the offending value
     * @param string $jsonPath Where it is, e.g. `$.users[2].balance`
     */
    public function __construct(string $reason, public readonly string $jsonPath)
    {
        parent::__construct("{$reason} at {$jsonPath}");
    }
}
