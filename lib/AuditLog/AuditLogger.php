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
	 * Longest message, before and after its placeholders are filled, and longest string parameter an ExApp may send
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
		$this->dispatch($operation->value, vsprintf($message, array_values($parameters)), $parameters);
	}

	/**
	 * Writes an entry on behalf of an ExApp, whose ID starts the message and is added as the `appId` parameter
	 *
	 * @param string $operation operation of at most 128 characters in the form `<appId>.entity.action`, the first part being the ID of the ExApp
	 * @param string $message message in which `{name}` is replaced by the value of the parameter `name`, and `{appId}` by the ID of the ExApp
	 * @param array<array-key, scalar|null> $parameters values for the placeholders of $message and more context
	 * @throws InvalidArgumentException if the app ID cannot start an operation, the operation has a newline, is not valid UTF-8, is longer than 128 characters, does not start with the app ID or is not in the form `<appId>.entity.action`, there are more than 32 parameters, a parameter is not a scalar or null, is not a finite number, its name is longer than 128 characters or its string is longer than 4096 characters, the message is empty, has a placeholder without a parameter or is longer than 4096 characters before or after its placeholders are filled, or a string is not valid UTF-8
	 */
	public function logForExApp(string $appId, string $operation, string $message, array $parameters = []): void {
		// The ID is the app part of the operation, where a dot would make it pass for another app
		if (preg_match('/^[a-z][a-z0-9_-]*$/D', $appId) !== 1) {
			throw new InvalidArgumentException(sprintf('ExApp ID %s cannot start an operation', $appId));
		}
		// CriticalActionPerformedEvent validates the rest of the form, but its `$` lets a trailing newline through
		if (str_contains($operation, "\n")) {
			throw new InvalidArgumentException('Operation must not contain a newline');
		}
		// CriticalActionPerformedEvent repeats an invalid operation in its error, which the response must be able to encode
		if (!mb_check_encoding($operation, 'UTF-8')) {
			throw new InvalidArgumentException('Operation must be valid UTF-8');
		}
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
		if ($message === '') {
			throw new InvalidArgumentException('Message must not be empty');
		}
		if (!mb_check_encoding($message, 'UTF-8')) {
			throw new InvalidArgumentException('Message must be valid UTF-8');
		}
		if (mb_strlen($message) > self::EX_APP_MAX_TEXT_LENGTH) {
			throw new InvalidArgumentException(sprintf('Message must not be longer than %d characters', self::EX_APP_MAX_TEXT_LENGTH));
		}
		$values = ['appId' => $appId];
		foreach ($parameters as $name => $value) {
			// PHP turns names of digits into integer keys
			$name = (string)$name;
			if (!mb_check_encoding($name, 'UTF-8')) {
				throw new InvalidArgumentException('Parameter names must be valid UTF-8');
			}
			if ($value !== null && !is_scalar($value)) {
				throw new InvalidArgumentException('Parameters must be scalars or null');
			}
			if (mb_strlen($name) > self::EX_APP_MAX_KEY_LENGTH) {
				throw new InvalidArgumentException(sprintf('Parameter name %s... must not be longer than %d characters', mb_substr($name, 0, self::EX_APP_MAX_KEY_LENGTH - 1), self::EX_APP_MAX_KEY_LENGTH));
			}
			if (is_string($value) && mb_strlen($value) > self::EX_APP_MAX_TEXT_LENGTH) {
				throw new InvalidArgumentException(sprintf('Parameter %s must not be longer than %d characters', $name, self::EX_APP_MAX_TEXT_LENGTH));
			}
			if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
				throw new InvalidArgumentException(sprintf('Parameter %s must be valid UTF-8', $name));
			}
			if (is_float($value) && !is_finite($value)) {
				throw new InvalidArgumentException(sprintf('Parameter %s must be a finite number', $name));
			}
			$values[$name] = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
		}
		// Filled by name, so the order of the parameters does not matter, and in one pass, so values are not filled again
		$message = preg_replace_callback('/\{([A-Za-z0-9_.-]+)\}/', static function (array $match) use ($values): string {
			if (!array_key_exists($match[1], $values)) {
				throw new InvalidArgumentException(sprintf('Message has the placeholder %s without a parameter', $match[0]));
			}
			return $values[$match[1]];
		}, $message);
		// Repeated placeholders could otherwise multiply the longest value
		if (mb_strlen($message) > self::EX_APP_MAX_TEXT_LENGTH) {
			throw new InvalidArgumentException(sprintf('Message must not be longer than %d characters after its placeholders are filled', self::EX_APP_MAX_TEXT_LENGTH));
		}
		$parameters['appId'] = $appId;
		// Starts with the ExApp, so that its messages cannot pass for those of Nextcloud or of another app
		$this->dispatch($operation, sprintf('ExApp %s: %s', $appId, $message), $parameters);
	}

	/**
	 * The logger replaces `{placeholders}` in the message, so braces become parentheses, and admin_audit
	 * formats the message again, so `%` is escaped
	 */
	private function dispatch(string $operation, string $message, array $parameters): void {
		$message = strtr($message, ['{' => '(', '}' => ')', '%' => '%%']);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent($message, $parameters, false, $operation));
	}
}
