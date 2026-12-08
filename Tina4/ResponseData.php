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
 * The response-data protocol (ADR-0050): a value that knows how it goes out
 * as JSON. ORM models, DatabaseResult and ModelCollection implement it, and
 * so may any application class. Whatever toResponseData() returns is
 * normalised again, at any depth, by the same strict rules.
 */
interface ResponseData
{
    /**
     * The value to serialise in place of this object.
     *
     * @return mixed Any value the strict JSON rules accept
     */
    public function toResponseData(): mixed;
}
