<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\AuditLog;

use OCA\AppAPI\AuditLog\AuditLogger;
use OCA\AppAPI\AuditLog\Operation;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditLoggerTest extends TestCase {
	public function testLogDispatchesACriticalActionWithTheOperation(): void {
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::callback(static function (CriticalActionPerformedEvent $event): bool {
				self::assertSame('Deploy daemon harp_proxy was unregistered', $event->getLogMessage());
				self::assertSame(['daemonName' => 'harp_proxy'], $event->getParameters());
				self::assertFalse($event->getObfuscateParameters());
				self::assertSame('app_api.daemon.unregistered', $event->getOperation());
				return true;
			}));

		(new AuditLogger($eventDispatcher))->log(Operation::DaemonUnregistered, 'Deploy daemon %s was unregistered', ['daemonName' => 'harp_proxy']);
	}

	public function testLogKeepsValuesFromChangingTheEntry(): void {
		$parameters = ['daemonName' => '{operation}{params}', 'host' => '100%s'];
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::callback(static function (CriticalActionPerformedEvent $event) use ($parameters): bool {
				self::assertSame('Deploy daemon (operation)(params) on 100%%s was registered', $event->getLogMessage());
				self::assertSame('Deploy daemon (operation)(params) on 100%s was registered', vsprintf($event->getLogMessage(), array_values($parameters)));
				self::assertSame($parameters, $event->getParameters());
				return true;
			}));

		(new AuditLogger($eventDispatcher))->log(Operation::DaemonRegistered, 'Deploy daemon %s on %s was registered', $parameters);
	}

	public function testLogForExAppFillsPlaceholdersByName(): void {
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::callback(static function (CriticalActionPerformedEvent $event): bool {
				self::assertSame('ExApp test_app: User alice created item doc1 in test_app', $event->getLogMessage());
				self::assertSame(['item.id' => 'doc1', 'user-name' => 'alice', 'appId' => 'test_app'], $event->getParameters());
				self::assertFalse($event->getObfuscateParameters());
				self::assertSame('test_app.item.created', $event->getOperation());
				return true;
			}));

		(new AuditLogger($eventDispatcher))->logForExApp('test_app', 'test_app.item.created', 'User {user-name} created item {item.id} in {appId}', ['item.id' => 'doc1', 'user-name' => 'alice']);
	}

	public function testLogForExAppKeepsValuesFromChangingTheEntry(): void {
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::callback(static function (CriticalActionPerformedEvent $event): bool {
				self::assertSame('ExApp test_app: Item (user) by (app)%%s at 100%% %%d %%1$s (params) (a b) ()', $event->getLogMessage());
				self::assertSame('ExApp test_app: Item (user) by (app)%s at 100% %d %1$s (params) (a b) ()', vsprintf($event->getLogMessage(), array_values($event->getParameters())));
				return true;
			}));

		(new AuditLogger($eventDispatcher))->logForExApp('test_app', 'test_app.item.created', 'Item {item} by {user} at 100% %d %1$s {params} {a b} {}', ['item' => '{user}', 'user' => '{app}%s', 'params' => '{params}']);
	}

	public function testLogForExAppWritesScalarsAsJson(): void {
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::callback(static function (CriticalActionPerformedEvent $event): bool {
				self::assertSame('ExApp test_app: null true false 3 1.5', $event->getLogMessage());
				return true;
			}));

		(new AuditLogger($eventDispatcher))->logForExApp('test_app', 'test_app.item.created', '{n} {t} {f} {i} {x}', ['n' => null, 't' => true, 'f' => false, 'i' => 3, 'x' => 1.5]);
	}

	public function testLogForExAppFillsPlaceholdersOfDigits(): void {
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::callback(static function (CriticalActionPerformedEvent $event): bool {
				self::assertSame('ExApp test_app: Copied a.txt to b.txt', $event->getLogMessage());
				return true;
			}));

		$parameters = json_decode('{"0": "a.txt", "1": "b.txt"}', true, flags: JSON_THROW_ON_ERROR);
		(new AuditLogger($eventDispatcher))->logForExApp('test_app', 'test_app.file.copied', 'Copied {0} to {1}', $parameters);
	}

	public function testLogForExAppAcceptsEntriesAtTheSizeLimits(): void {
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects(self::once())->method('dispatchTyped');

		$parameters = array_fill_keys(array_map(static fn (int $i): string => 'p' . $i, range(1, 32)), 'abcd');
		$parameters['p1'] = str_repeat('ä', 4096);
		$parameters[str_repeat('k', 128)] = $parameters['p32'];
		unset($parameters['p32']);
		(new AuditLogger($eventDispatcher))->logForExApp('test_app', 'test_app.item.created', str_repeat('ä', 4092) . '{p2}', $parameters);
	}

	public function testLogForExAppAcceptsAppIdWithHyphenAndDigitAndOperationAtTheLengthLimit(): void {
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects(self::once())->method('dispatchTyped');

		$operation = 'test-app2.item.' . str_repeat('a', 113);
		self::assertSame(128, strlen($operation));
		(new AuditLogger($eventDispatcher))->logForExApp('test-app2', $operation, 'Created', []);
	}

	public static function dataInvalidExAppEntries(): array {
		return [
			'empty app ID' => ['', 'test_app.item.created', 'Created', []],
			'app ID with a dot' => ['files.file', 'files.file.deleted', 'Deleted', []],
			'operation of another app' => ['test_app', 'app_api.ex_app.enabled', 'ExApp enabled', []],
			'operation of an app whose ID starts the same' => ['test', 'test_app.item.created', 'Created', []],
			'operation without entity' => ['test_app', 'test_app.created', 'Created', []],
			'operation too long' => ['test_app', 'test_app.item.' . str_repeat('a', 115), 'Created', []],
			'operation with a trailing newline' => ['test_app', "test_app.item.created\n", 'Created', []],
			'operation not in UTF-8' => ['test_app', "test_app.item.created\xff", 'Created', []],
			'operation with uppercase action' => ['test_app', 'test_app.item.Created', 'Created', []],
			'operation with extra segment' => ['test_app', 'test_app.item.sub.created', 'Created', []],
			'app ID starting with a digit' => ['1test', '1test.item.created', 'Created', []],
			'reserved parameter' => ['test_app', 'test_app.item.created', 'Created for {appId}', ['appId' => 'other_app']],
			'nested parameter' => ['test_app', 'test_app.item.created', 'Created {item}', ['item' => ['a']]],
			'infinite number' => ['test_app', 'test_app.item.created', 'Created', ['size' => INF]],
			'not a number' => ['test_app', 'test_app.item.created', 'Created', ['size' => NAN]],
			'placeholder without a parameter' => ['test_app', 'test_app.item.created', 'Created {item}', []],
			'misspelled placeholder' => ['test_app', 'test_app.item.created', 'Created {itme}', ['item' => 'a']],
			'empty message' => ['test_app', 'test_app.item.created', '', []],
			'message not in UTF-8' => ['test_app', 'test_app.item.created', "Created \xff", []],
			'parameter name not in UTF-8' => ['test_app', 'test_app.item.created', 'Created', ["item\xff" => 'a']],
			'parameter not in UTF-8' => ['test_app', 'test_app.item.created', 'Created {item}', ['item' => "a\xff"]],
			'message too long' => ['test_app', 'test_app.item.created', str_repeat('a', 4097), []],
			'message too long after filling' => ['test_app', 'test_app.item.created', '{item}{item}', ['item' => str_repeat('a', 2049)]],
			'parameter too long' => ['test_app', 'test_app.item.created', 'Created', ['item' => str_repeat('a', 4097)]],
			'parameter name too long' => ['test_app', 'test_app.item.created', 'Created', [str_repeat('k', 129) => 'a']],
			'too many parameters' => ['test_app', 'test_app.item.created', 'Created', array_fill_keys(array_map(static fn (int $i): string => 'p' . $i, range(1, 33)), 'a')],
		];
	}

	#[DataProvider('dataInvalidExAppEntries')]
	public function testLogForExAppRejectsInvalidEntries(string $appId, string $operation, string $message, array $parameters): void {
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects(self::never())->method('dispatchTyped');

		try {
			(new AuditLogger($eventDispatcher))->logForExApp($appId, $operation, $message, $parameters);
			self::fail('The entry was accepted');
		} catch (\InvalidArgumentException $e) {
			// The error goes back to the ExApp in the response
			self::assertTrue(mb_check_encoding($e->getMessage(), 'UTF-8'), 'The error is not valid UTF-8');
		}
	}
}
