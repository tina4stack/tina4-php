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
 * A rate-limit or trusted-proxy setting (TINA4_RATE_LIMIT, TINA4_RATE_WINDOW,
 * TINA4_RATE_LIMIT_URL, TINA4_TRUSTED_PROXIES) holds a value that cannot work,
 * memory:// would be shared by several processes, or the shared provider does
 * not answer at startup (ADR-0049). The message names the setting.
 *
 * Thrown from App::start(): the built-in server does not start, and under a
 * web server (php-fpm, Apache, `php -S`) every request answers 500 with the
 * message in the log, as for a file that fails to load (ADR-0112).
 */
class RateLimitConfigError extends \RuntimeException
{
}
