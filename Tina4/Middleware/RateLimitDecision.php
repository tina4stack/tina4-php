<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Middleware;

/**
 * One consume's answer (ADR-0049): whether the request may go on, and the
 * numbers the rate headers carry.
 */
final class RateLimitDecision
{
    /**
     * @param bool $allowed The request may go on
     * @param int $limit The bucket's capacity
     * @param int $remaining Whole tokens left
     * @param int $reset Absolute Unix seconds at which the bucket is full again
     * @param int $retryAfter Seconds until the next whole token; 0 when allowed, at least 1 when not
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly int $limit,
        public readonly int $remaining,
        public readonly int $reset,
        public readonly int $retryAfter,
    ) {
    }

    /**
     * The decision as a map.
     *
     * @return array{allowed: bool, limit: int, remaining: int, reset: int, retry_after: int}
     */
    public function toArray(): array
    {
        return ['allowed' => $this->allowed, 'limit' => $this->limit, 'remaining' => $this->remaining,
            'reset' => $this->reset, 'retry_after' => $this->retryAfter];
    }
}
