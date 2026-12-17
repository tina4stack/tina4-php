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
 * A `$foreignKeys` entry with `'constraint' => true` on an engine Tina4 keeps
 * free of foreign keys (Firebird). tina4: ADR-0122 decision 5 - raised by
 * ORM::createTable(), not logged, because a silently missing constraint means a
 * cascade that never happens.
 */
class ForeignKeyNotSupportedError extends \RuntimeException
{
}
