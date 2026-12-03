<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Exceptions;

/** A settings validation error with a message suitable for the calling ExApp. */
class InvalidSettingsFormException extends \InvalidArgumentException {
}
