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
 * A registered middleware class has no hook, so it would never run (ADR-0123).
 *
 * Thrown from App::start(): the built-in server does not start (the message
 * goes to stderr and the process exits 1), and under a web server every request
 * answers 500 with the message in the log, like a file that fails to load
 * (ADR-0112).
 */
class MiddlewareConfigError extends \RuntimeException
{
}
