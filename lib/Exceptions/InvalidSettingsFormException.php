<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Exceptions;

use Exception;

/**
 * A settings form of an ExApp that Nextcloud cannot show, the message says why
 */
class InvalidSettingsFormException extends Exception {
}
