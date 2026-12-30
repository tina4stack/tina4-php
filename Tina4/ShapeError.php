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
 * Thrown by Shape::read() with every problem found, in declaration order.
 *
 * Each problem is `['field' => 'lines[0].quantity', 'message' => 'lines[0].quantity must be an integer']`.
 * The exception message is the first problem's message.
 */
class ShapeError extends \InvalidArgumentException
{
    /**
     * @param array<int, array{field: string, message: string}> $problems Every problem found
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct($problems[0]['message'] ?? 'the data does not fit the shape');
    }
}
