<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\AppInfo;

use OCA\TownSquare\Dashboard\Widget;
use OCA\TownSquare\Listener\GroupMembershipListener;
use OCA\TownSquare\Listener\NavigationBadgeListener;
use OCA\TownSquare\Listener\UserDeletedListener;
use OCA\TownSquare\Notification\Notifier;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'townsquare';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerNotifierService(Notifier::class);
		$context->registerDashboardWidget(Widget::class);
		// Higher priority runs first, so another app's failing handler cannot stop this cleanup.
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class, 100);
		$context->registerEventListener(UserAddedEvent::class, GroupMembershipListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, GroupMembershipListener::class);
		$context->registerEventListener(BeforeTemplateRenderedEvent::class, NavigationBadgeListener::class);
	}

	public function boot(IBootContext $context): void {
	}
}
