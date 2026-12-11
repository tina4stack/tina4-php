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
 * A middleware hook returned a value outside its result table (ADR-0045).
 *
 * Never thrown to the caller: the dispatcher logs it, naming the middleware
 * and hook, and answers the negotiated 500.
 */
class MiddlewareProtocolError extends \TypeError
{
}
