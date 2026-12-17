<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4;

use Tina4\Middleware\RateLimitConfigError;

/**
 * TINA4_TRUSTED_PROXIES holds an entry that cannot work (ADR-0049).
 *
 * A RateLimitConfigError, because the setting decides the rate limiter's
 * client key and is checked with the rest of the policy at startup: the
 * built-in server does not start, and under a web server every request
 * answers 500 naming the setting.
 */
class TrustedProxyConfigError extends RateLimitConfigError
{
}
