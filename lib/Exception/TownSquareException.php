<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Exception;

use Exception;

/**
 * Base class for errors that are safe to show to the user. The controllers map
 * the subclasses to HTTP status codes.
 */
abstract class TownSquareException extends Exception {
}
