<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 */

namespace Tina4;

/**
 * A request body over the cap that applies to it: TINA4_MAX_UPLOAD_SIZE, or the
 * matched route's maxBodySize (ADR-0121). The message is the 413 wording.
 *
 * Extends \RuntimeException, which Request threw before this class existed, so
 * a caller that catches that still catches this.
 */
class PayloadTooLarge extends \RuntimeException
{
}
