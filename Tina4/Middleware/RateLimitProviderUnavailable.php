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
 * The shared rate-limit provider (Redis/Valkey) did not answer. Internal: the
 * coordinator turns it into fail-open plus a bounded diagnostic, and startup
 * into a RateLimitConfigError naming TINA4_RATE_LIMIT_URL.
 */
class RateLimitProviderUnavailable extends \RuntimeException
{
}
