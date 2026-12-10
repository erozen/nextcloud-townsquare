<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Exception;

/** The post, comment, image or user does not exist (HTTP 404). */
class NotFoundException extends TownSquareException {
}
