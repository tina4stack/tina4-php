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
 * The provider's discovery document could not be fetched (network, HTTP or a
 * body that is not a JSON object). Not a configuration error: the SSO routes
 * answer 503 SSO_PROVIDER_UNAVAILABLE and the fetch is retried later.
 */
class SsoProviderUnavailable extends SsoError
{
}
