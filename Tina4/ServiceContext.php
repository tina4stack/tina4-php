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
 * The context ServiceRunner hands every service handler.
 *
 * `running` is read live: it turns false once ServiceRunner::stop() has
 * written the service's stop file or ServiceRunner::shutdown() has been
 * called, so a daemon handler can loop on `while ($context->running)` and
 * end between jobs. A handler may also set it to false to end itself.
 * Same meaning as `context.running` in tina4-ruby and tina4-nodejs.
 *
 * Other properties may be added by a handler, as on the plain object this
 * class replaced.
 */
#[\AllowDynamicProperties]
final class ServiceContext
{
    /** @var bool Set once a handler assigns running = false. */
    private bool $endedByHandler = false;

    /**
     * Build a context for one run of a service handler.
     *
     * @param string   $name          Service name
     * @param int      $lastRun       Timestamp of the previous run (0 = never)
     * @param object   $logger        Logger with debug/info/warning/error methods
     * @param \Closure $stopRequested Returns true once the runner wants the service to stop
     */
    public function __construct(
        public string $name,
        public int $lastRun,
        public object $logger,
        private \Closure $stopRequested,
    ) {
    }

    /**
     * Read `running`, live.
     *
     * @param string $key Property name
     * @return mixed True while the service should keep running, for `running`; null otherwise
     */
    public function __get(string $key): mixed
    {
        if ($key === 'running') {
            return !$this->endedByHandler && !($this->stopRequested)();
        }
        return null;
    }

    /**
     * Let a handler end itself with `$context->running = false`.
     *
     * @param string $key   Property name
     * @param mixed  $value New value
     * @return void
     */
    public function __set(string $key, mixed $value): void
    {
        if ($key === 'running') {
            $this->endedByHandler = !$value;
            return;
        }
        $this->{$key} = $value;
    }

    /**
     * Report `running` as set, so isset($context->running) is true.
     *
     * @param string $key Property name
     * @return bool True for `running`
     */
    public function __isset(string $key): bool
    {
        return $key === 'running';
    }
}
