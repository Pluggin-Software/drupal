<?php

declare(strict_types=1);

namespace estuaries_modules\Drupal;

use RuntimeException;

/**
 * A Drupal JSON:API call that did not succeed. The message is built from
 * Drupal's own error envelope (or a transport/redirect/permission problem
 * described in words); it never carries the API username or password.
 * $code is the HTTP status where one exists, 0 for a transport failure.
 */
final class DrupalError extends RuntimeException
{
}
