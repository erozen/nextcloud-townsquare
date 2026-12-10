<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Exception;

/** The request was understood but its content is not acceptable (HTTP 400). */
class ValidationException extends TownSquareException {
}
