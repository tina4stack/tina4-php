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
 * One shutdown registration. remove() takes back exactly that registration:
 * the same callback registered twice is two registrations, and removing one
 * leaves the other. A second remove() does nothing.
 */
final class ShutdownHandle
{
    private ?\Closure $remover;

    /**
     * @param \Closure $remover Removes this one registration from its coordinator.
     */
    public function __construct(\Closure $remover)
    {
        $this->remover = $remover;
    }

    /**
     * Remove the registration; harmless when it is already gone.
     *
     * @return void
     */
    public function remove(): void
    {
        $remover = $this->remover;
        $this->remover = null;
        if ($remover !== null) {
            $remover();
        }
    }
}
