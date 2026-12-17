<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Middleware;

use Tina4\DotEnv;
use Tina4\Middleware;
use Tina4\Request;
use Tina4\Response;
use Tina4\TrustedProxy;

/**
 * Rate limiting as ADR-0049 settles it (amended 2026-12-08: OFF by default):
 * one token bucket per canonical client address, owned by one coordinator per
 * process.
 *
 * App::start() reads the policy once (loadPolicy()). The router's first stage
 * (stage()) takes one token per request before route matching and the auth
 * gate, so a 404, a static file and a failed sign-in count; health and
 * readiness probes and a valid CORS preflight never do. The decision is kept
 * per request, so RateLimiter's global hook and RateLimiterMiddleware never
 * count the same request twice, and the X-RateLimit-* fields are written last
 * (finalHeaders()), where a route cannot overwrite them. The refusal is the
 * canonical 429 of rate_limit_contract.json.
 */
final class RateLimit
{
    private static ?RateLimitPolicy $policy = null;

    private static ?RateLimitCoordinator $coordinator = null;

    /** @var \WeakMap<Request, array{0: ?RateLimitDecision}>|null Each request's decision, taken once. */
    private static ?\WeakMap $decisions = null;

    /** @var array<string, true> Notices already logged, so each is logged once. */
    private static array $logged = [];

    /**
     * Read and check the policy once, at startup.
     *
     * With limiting on this also checks the topology (memory:// with more than
     * one worker) and that a shared provider answers, so a deployment that
     * cannot hold its quota never starts.
     *
     * @return RateLimitPolicy
     * @throws RateLimitConfigError naming the setting that cannot work
     */
    public static function loadPolicy(): RateLimitPolicy
    {
        $policy = RateLimitPolicy::parse();
        $workers = RateLimitPolicy::effectiveWorkers();
        RateLimitPolicy::validateTopology($policy->enabled, $policy->url, $workers);
        $coordinator = new RateLimitCoordinator($policy);
        if ($policy->enabled) {
            try {
                $coordinator->store->ping();
            } catch (RateLimitProviderUnavailable $error) {
                $coordinator->close();
                throw new RateLimitConfigError(
                    "TINA4_RATE_LIMIT_URL='" . RateLimitPolicy::redactUrl($policy->url) . "' is unreachable ("
                    . RateLimitPolicy::redactUrl($error->getMessage()) . '). Start the provider, fix the URL, or use '
                    . 'memory:// with one worker.'
                );
            }
        }
        $old = self::$coordinator;
        self::$policy = $policy;
        self::$coordinator = $coordinator;
        if ($old !== null && $old !== $coordinator) {
            $old->close();
        }
        if ($policy->enabled && RateLimitPolicy::parseUrl($policy->url)['scheme'] !== 'memory') {
            // A shared provider is an ACTIVATED dependency, so it gates readiness
            // (ADR-0046 decision D). The check reads the degraded flag only: no
            // network call, so it can never be the slow part of a probe.
            \Tina4\Readiness::registerFramework('rate_limit', [self::class, 'readinessCheck']);
        }

        if ($policy->off) {
            self::logOnce('off', 'warning', 'TINA4_RATE_LIMIT=' . DotEnv::getEnv('TINA4_RATE_LIMIT') . ': rate limiting disabled.');
        } elseif ($policy->enabled) {
            $scheme = RateLimitPolicy::parseUrl($policy->url)['scheme'];
            $shown = $workers === RateLimitPolicy::FRESH_PROCESS ? 'one per request' : (string)$workers;
            self::logOnce(
                "on:{$policy->limit}:{$policy->window}:{$policy->url}",
                'info',
                "Rate limiting on: {$policy->limit} per {$policy->window}s, store {$scheme}, "
                . count(TrustedProxy::networks()) . " trusted proxy entries, {$shown} worker(s)."
            );
        }
        return $policy;
    }

    /**
     * The policy read at startup. Before anything has started (a script, or a
     * dispatch without App::start()) it is read from the environment each
     * time, without being kept.
     *
     * @return RateLimitPolicy
     * @throws RateLimitConfigError When the environment holds a value that cannot work
     */
    public static function policy(): RateLimitPolicy
    {
        return self::$policy ?? RateLimitPolicy::parse();
    }

    /**
     * The process's one coordinator, built from the current policy on first use.
     *
     * @return RateLimitCoordinator
     * @throws RateLimitConfigError When the environment holds a value that cannot work, or limiting
     *                              is on with memory:// where more than one process serves
     */
    public static function coordinator(): RateLimitCoordinator
    {
        if (self::$coordinator === null) {
            $policy = self::policy();
            if (self::$policy === null) {
                // Nothing loaded the policy (a front controller that dispatches
                // without App::start()): the topology still has to hold.
                RateLimitPolicy::validateTopology($policy->enabled, $policy->url, RateLimitPolicy::effectiveWorkers());
            }
            self::$coordinator = new RateLimitCoordinator($policy);
        }
        return self::$coordinator;
    }

    /**
     * Whether the shared provider is unreachable (a readiness signal).
     *
     * @return bool True from the first failed consume until the provider answers again
     */
    public static function isDegraded(): bool
    {
        return self::$coordinator !== null && self::$coordinator->isDegraded();
    }

    /**
     * The framework `rate_limit` readiness check: ready unless the shared provider is degraded.
     *
     * @return bool True while the provider answers
     */
    public static function readinessCheck(): bool
    {
        return !self::isDegraded();
    }

    /**
     * Forget the loaded policy, its buckets and the logged-once ledger (for tests).
     *
     * @return void
     */
    public static function reset(): void
    {
        $old = self::$coordinator;
        self::$policy = null;
        self::$coordinator = null;
        self::$decisions = null;
        self::$logged = [];
        $old?->close();
    }

    /**
     * The bucket key for a client address: "ip:<address>", or "ip:unknown".
     *
     * @param string $ip The canonical client address, "" when unknown
     * @return string
     */
    public static function clientKey(string $ip): string
    {
        return $ip !== '' ? "ip:{$ip}" : 'ip:unknown';
    }

    /**
     * A valid CORS preflight: OPTIONS with an Origin and an
     * Access-Control-Request-Method. It is never counted.
     *
     * @param Request $request
     * @return bool
     */
    public static function isPreflight(Request $request): bool
    {
        return strtoupper((string)$request->method) === 'OPTIONS'
            && trim((string)($request->header('Origin') ?? '')) !== ''
            && trim((string)($request->header('Access-Control-Request-Method') ?? '')) !== '';
    }

    /**
     * The global policy's decision for this request, consumed at most once.
     *
     * A second call for the same request returns the first answer instead of
     * taking a second token.
     *
     * @param Request $request
     * @return RateLimitDecision|null Null when not limited: switched off, a probe, a preflight, or the provider is down
     * @throws RateLimitConfigError When the environment holds a value that cannot work
     */
    public static function decide(Request $request): ?RateLimitDecision
    {
        self::$decisions ??= new \WeakMap();
        if (isset(self::$decisions[$request])) {
            return self::$decisions[$request][0];
        }
        $policy = self::policy();
        $decision = null;
        if (!$policy->off && !$policy->isProbe((string)$request->path) && !self::isPreflight($request)) {
            $decision = self::coordinator()->consume(self::clientKey((string)$request->ip));
        }
        self::$decisions[$request] = [$decision];
        return $decision;
    }

    /**
     * The decision already taken for this request, if any.
     *
     * @param Request $request
     * @return RateLimitDecision|null
     */
    public static function decided(Request $request): ?RateLimitDecision
    {
        return self::$decisions !== null && isset(self::$decisions[$request]) ? self::$decisions[$request][0] : null;
    }

    /**
     * Take the decision in the built-in server's parent, before it forks the
     * request. The parent is the process's one coordinator: a memory:// count
     * outlives the child that serves the request, and a provider outage is
     * logged at most once a minute and reported degraded across requests. The
     * child inherits the decision and never consumes again.
     *
     * @param Request $request
     * @return void
     * @throws RateLimitConfigError When the environment holds a value that cannot work
     */
    public static function decideBeforeFork(Request $request): void
    {
        if (self::policy()->enabled) {
            self::decide($request);
        }
    }

    /**
     * The dispatcher's stage: the canonical 429 for a client over its limit, else null.
     *
     * Runs only while TINA4_RATE_LIMIT turns limiting on. The refusal carries
     * the CORS headers of an allowed Origin when CorsMiddleware is registered
     * globally; the router adds the security headers and strips a HEAD body.
     *
     * @param Request $request
     * @param Response $response The response the refusal is written into
     * @return Response|null The 429, or null to go on
     * @throws RateLimitConfigError When the environment holds a value that cannot work
     */
    public static function stage(Request $request, Response $response): ?Response
    {
        if (!self::policy()->enabled) {
            return null;
        }
        $decision = self::decide($request);
        if ($decision === null || $decision->allowed) {
            return null;
        }
        self::writeDenied($response, $decision);
        if (in_array(CorsMiddleware::class, Middleware::getGlobal(), true)) {
            $origin = $request->header('Origin');
            $sameOrigin = CorsMiddleware::isSameOrigin($origin, $request);
            foreach ((new CorsMiddleware())->getHeaders($origin, $sameOrigin) as $name => $value) {
                $response->header($name, $value);
            }
        }
        return $response;
    }

    /**
     * Write the global decision's X-RateLimit-* fields on the final response,
     * replacing anything a route or middleware set under those names.
     *
     * @param Request $request
     * @param Response $response The response about to be sent
     * @return void
     */
    public static function finalHeaders(Request $request, Response $response): void
    {
        $decision = self::decided($request);
        if ($decision !== null && $decision->allowed) {
            self::applyHeaders($response, $decision);
        }
    }

    /**
     * The canonical 429 body: {"error":"Too Many Requests","status":429,"retry_after":N}.
     *
     * @param RateLimitDecision $decision
     * @return string
     */
    public static function deniedBody(RateLimitDecision $decision): string
    {
        return '{"error":"Too Many Requests","status":429,"retry_after":' . $decision->retryAfter . '}';
    }

    /**
     * Set X-RateLimit-Limit, -Remaining and -Reset (absolute Unix seconds).
     *
     * @param Response $response
     * @param RateLimitDecision $decision
     * @return void
     */
    public static function applyHeaders(Response $response, RateLimitDecision $decision): void
    {
        $response->header('X-RateLimit-Limit', (string)$decision->limit);
        $response->header('X-RateLimit-Remaining', (string)$decision->remaining);
        $response->header('X-RateLimit-Reset', (string)$decision->reset);
    }

    /**
     * Turn a response into the canonical 429 (rate_limit_contract.json wire.denied).
     *
     * @param Response $response
     * @param RateLimitDecision $decision A refusal
     * @return Response The same response
     */
    public static function writeDenied(Response $response, RateLimitDecision $decision): Response
    {
        $response->json(['error' => 'Too Many Requests', 'status' => 429, 'retry_after' => $decision->retryAfter], 429);
        $response->header('Cache-Control', 'no-store');
        $response->header('Retry-After', (string)$decision->retryAfter);
        self::applyHeaders($response, $decision);
        return $response;
    }

    private static function logOnce(string $key, string $level, string $message): void
    {
        if (isset(self::$logged[$key])) {
            return;
        }
        self::$logged[$key] = true;
        RateLimitCoordinator::log($level, $message);
    }
}
