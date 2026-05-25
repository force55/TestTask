<?php

declare(strict_types=1);

/**
 * Entry point. Parses CLI args and delegates to CreateDraftCommand.
 *
 * Usage:
 *   php create-draft.php <site-url> <login> <password>
 *
 * Exit codes:
 *   0 — success, post ID printed to stdout
 *   1 — usage or request error, message printed to stderr
 */

require __DIR__ . '/vendor/autoload.php';

use WpDraft\CreateDraftCommand;

exit((new CreateDraftCommand())->run($argv));
