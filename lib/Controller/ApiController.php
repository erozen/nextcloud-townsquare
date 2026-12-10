<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Controller;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Exception\ForbiddenException;
use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Exception\ValidationException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Shared plumbing for the JSON controllers: turns service exceptions into HTTP errors.
 */
abstract class ApiController extends Controller {
	public function __construct(
		IRequest $request,
		protected LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @param callable(): mixed $action
	 */
	protected function respond(callable $action): DataResponse {
		try {
			return new DataResponse($action());
		} catch (ValidationException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (NotFoundException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('Town Square request failed: ' . $e->getMessage(), ['exception' => $e]);
			return new DataResponse(['message' => 'Something went wrong.'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
