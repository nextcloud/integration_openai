<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Tests\Unit\Service;

use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\Service\TaskUserL10n;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TaskUserL10nTest extends TestCase {
	private IUserManager&MockObject $userManager;
	private IFactory&MockObject $l10nFactory;
	private IL10N&MockObject $fallbackL10n;
	private TaskUserL10n $taskUserL10n;

	protected function setUp(): void {
		parent::setUp();
		$this->userManager = $this->createMock(IUserManager::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->fallbackL10n = $this->createMock(IL10N::class);
		$this->taskUserL10n = new TaskUserL10n($this->userManager, $this->l10nFactory, $this->fallbackL10n);
	}

	public function testGetReturnsFallbackForAnonymousTask(): void {
		$this->userManager->expects($this->never())->method('get');
		$this->l10nFactory->expects($this->never())->method('get');

		$this->assertSame($this->fallbackL10n, $this->taskUserL10n->get(null));
	}

	public function testGetReturnsFallbackForUnknownUser(): void {
		$this->userManager->method('get')->with('ghost')->willReturn(null);
		$this->l10nFactory->expects($this->never())->method('get');

		$this->assertSame($this->fallbackL10n, $this->taskUserL10n->get('ghost'));
	}

	public function testGetReturnsL10nInTheUsersLanguage(): void {
		$user = $this->createMock(IUser::class);
		$userL10n = $this->createMock(IL10N::class);

		$this->userManager->method('get')->with('alice')->willReturn($user);
		$this->l10nFactory->method('getUserLanguage')->with($user)->willReturn('fr');
		$this->l10nFactory->method('get')->with(Application::APP_ID, 'fr')->willReturn($userL10n);

		$this->assertSame($userL10n, $this->taskUserL10n->get('alice'));
	}

	public function testGetCachesResolvedL10nPerUser(): void {
		$user = $this->createMock(IUser::class);
		$userL10n = $this->createMock(IL10N::class);

		$this->userManager->expects($this->once())->method('get')->with('alice')->willReturn($user);
		$this->l10nFactory->expects($this->once())->method('getUserLanguage')->with($user)->willReturn('fr');
		$this->l10nFactory->expects($this->once())->method('get')->with(Application::APP_ID, 'fr')->willReturn($userL10n);

		$this->assertSame($userL10n, $this->taskUserL10n->get('alice'));
		$this->assertSame($userL10n, $this->taskUserL10n->get('alice'));
	}
}
