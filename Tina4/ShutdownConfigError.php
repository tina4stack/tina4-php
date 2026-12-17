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
 * TINA4_SHUTDOWN_TIMEOUT holds a value that cannot be a shutdown budget (ADR-0047).
 *
 * Thrown from App::start(): the built-in server does not start, and under a
 * web server (php-fpm, Apache, `php -S`) every request answers 500 with the
 * message in the log, as for a bad rate-limit setting.
 */
class ShutdownConfigError extends \RuntimeException
{
}
