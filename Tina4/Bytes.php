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
 * A byte string (ADR-0050).
 *
 * PHP has one string type, so a plain string is taken as text. Wrap binary
 * data in Bytes to say it is bytes: a handler that returns one answers
 * `application/octet-stream`, and one inside a JSON structure is base64.
 *
 *     return new Bytes($png);                         // octet-stream
 *     return ['avatar' => new Bytes($png)];           // {"avatar":"iVBORw0..."}
 */
final class Bytes implements \Stringable
{
    /**
     * Wrap raw bytes.
     *
     * @param string $bytes The bytes, unchanged
     */
    public function __construct(public readonly string $bytes)
    {
    }

    /**
     * The raw bytes.
     *
     * @return string The bytes, unchanged
     */
    public function __toString(): string
    {
        return $this->bytes;
    }
}
