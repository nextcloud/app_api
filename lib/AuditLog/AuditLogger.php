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
	/**
	 * Longest message and string parameter an ExApp may send, same limit as for other text from ExApps.
	 * It's considered separately for messages and parameters' texts.
	 */
	private const EX_APP_MAX_TEXT_LENGTH = 4096;
	private const EX_APP_MAX_KEY_LENGTH = 128;
	private const EX_APP_MAX_OPERATION_LENGTH = 128;
	private const EX_APP_MAX_PARAMETERS = 32;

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
	 * @param string $operation operation of at most 128 characters in the form `<appId>.entity.action`, the first part being the ID of the ExApp
	 * @param string $message message with a `%s` placeholder for each of the first parameters; `%%` writes a `%`, other directives are rejected
	 * @param array<string, scalar|null> $parameters named values for the placeholders of $message, bound by position in the order of the keys, optionally followed by more context
	 * @throws InvalidArgumentException if the app ID is empty, the operation is longer than 128 characters, does not start with the app ID or is not in the form `<appId>.entity.action`, a parameter is not a scalar or null, the message or a string parameter is longer than 4096 characters, there are more than 32 parameters, or any parameter key is longer than 128 characters, or the message has a directive other than `%s` and `%%` or more placeholders than parameters
	 */
	public function logForExApp(string $appId, string $operation, string $message, array $parameters = []): void {
		if ($appId === '') {
			throw new InvalidArgumentException('App ID must not be empty');
		}
		// CriticalActionPerformedEvent validates the rest of the form, but its `$` lets a trailing newline through
		$operation = rtrim($operation, "\n");
		if (strlen($operation) > self::EX_APP_MAX_OPERATION_LENGTH) {
			throw new InvalidArgumentException(sprintf('Operation must not be longer than %d characters', self::EX_APP_MAX_OPERATION_LENGTH));
		}
		if (!str_starts_with($operation, $appId . '.')) {
			throw new InvalidArgumentException(sprintf('Operation must be in the form %s.entity.action', $appId));
		}
		if (array_key_exists('appId', $parameters)) {
			throw new InvalidArgumentException('Parameter appId is reserved');
		}
		if (count($parameters) > self::EX_APP_MAX_PARAMETERS) {
			throw new InvalidArgumentException(sprintf('At most %d parameters are allowed', self::EX_APP_MAX_PARAMETERS));
		}
		if (mb_strlen($message) > self::EX_APP_MAX_TEXT_LENGTH) {
			throw new InvalidArgumentException(sprintf('Message must not be longer than %d characters', self::EX_APP_MAX_TEXT_LENGTH));
		}
		foreach ($parameters as $name => $value) {
			if (!is_string($name) || ($value !== null && !is_scalar($value))) {
				throw new InvalidArgumentException('Parameters must be named and be scalars or null');
			}
			if (mb_strlen($name) > self::EX_APP_MAX_KEY_LENGTH) {
				throw new InvalidArgumentException(sprintf('Parameter name %s... must not be longer than %d characters', mb_substr($name, 0, self::EX_APP_MAX_KEY_LENGTH - 1), self::EX_APP_MAX_KEY_LENGTH));
			}
			if (is_string($value) && mb_strlen($value) > self::EX_APP_MAX_TEXT_LENGTH) {
				throw new InvalidArgumentException(sprintf('Parameter %s must not be longer than %d characters', $name, self::EX_APP_MAX_TEXT_LENGTH));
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
