<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\AuditLog;

use InvalidArgumentException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Writes entries to the admin audit log
 */
class AuditLogger {
	public function __construct(
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	/**
	 * @param string $message message with a `%s` placeholder for each of the first parameters
	 * @param array<string, mixed> $parameters named values for the placeholders of $message, in order, optionally followed by more context
	 */
	public function log(Operation $operation, string $message, array $parameters = []): void {
		$this->dispatch($operation->value, $message, $parameters);
	}

	/**
	 * Writes an entry on behalf of an ExApp, whose ID is added as the `appId` parameter
	 *
	 * @param string $operation operation in the form `<appId>.entity.action`, the first part being the ID of the ExApp
	 * @param string $message message with a `%s` placeholder for each of the first parameters; `%%` writes a `%`, other directives are rejected
	 * @param array<string, scalar|null> $parameters named values for the placeholders of $message, in order, optionally followed by more context
	 * @throws InvalidArgumentException if the app ID is empty, the operation does not start with the app ID or is not in the form `<appId>.entity.action`, a parameter is not a scalar or null, or the message has a directive other than `%s` and `%%` or more placeholders than parameters
	 */
	public function logForExApp(string $appId, string $operation, string $message, array $parameters = []): void {
		if ($appId === '') {
			throw new InvalidArgumentException('App ID must not be empty');
		}
		if (!str_starts_with($operation, $appId . '.')) {
			throw new InvalidArgumentException(sprintf('Operation must be in the form %s.entity.action', $appId));
		}
		if (array_key_exists('appId', $parameters)) {
			throw new InvalidArgumentException('Parameter appId is reserved');
		}
		foreach ($parameters as $name => $value) {
			if (!is_string($name) || ($value !== null && !is_scalar($value))) {
				throw new InvalidArgumentException('Parameters must be named and be scalars or null');
			}
		}
		// Directives like `%c` or `%1073741824s` would write braces past the escaping or exhaust the memory
		$directives = str_replace('%%', '', $message);
		if (preg_match('/%(?!s)/', $directives)) {
			throw new InvalidArgumentException('Message must only contain %s and %% directives');
		}
		// Counted before appId is added, which would otherwise fill a missing placeholder
		if (substr_count($directives, '%s') > count($parameters)) {
			throw new InvalidArgumentException('Message has more placeholders than parameters');
		}
		$parameters['appId'] = $appId;
		$this->dispatch($operation, $message, $parameters);
	}

	private function dispatch(string $operation, string $message, array $parameters): void {
		$message = self::escape(vsprintf($message, array_values($parameters)));
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent($message, $parameters, false, $operation));
	}

	/**
	 * The logger replaces `{placeholders}` in the message, so braces become parentheses, and admin_audit
	 * formats the message again, so values are escaped here
	 */
	private static function escape(string $value): string {
		return strtr($value, ['{' => '(', '}' => ')', '%' => '%%']);
	}
}
