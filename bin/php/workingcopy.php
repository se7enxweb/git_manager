#!/usr/bin/env php
<?php
/**
 * The git working copies of packages and extensions (extension/<name>): clone at a tag, status and local changes,
 * update to a tag with a record for the rollback, rollback, stash. Private repositories take their SSH key or HTTPS
 * token from the kernel's secret store by name (--key=<secret>).
 *
 * Usage (from the installation root):
 *   php extension/git_manager/bin/php/workingcopy.php status <path> [--json]
 *   php extension/git_manager/bin/php/workingcopy.php tags <path> [--key=<secret>]
 *   php extension/git_manager/bin/php/workingcopy.php clone <address> <path> [--ref=<tag>] [--key=<secret>] [--operation=<id>]
 *   php extension/git_manager/bin/php/workingcopy.php update <path> --ref=<tag> [--local-changes=refuse|stash] [--key=<secret>] [--operation=<id>]
 *   php extension/git_manager/bin/php/workingcopy.php rollback --operation=<id>
 *   php extension/git_manager/bin/php/workingcopy.php stash <path>
 *   php extension/git_manager/bin/php/workingcopy.php records [--json]
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package GitManager
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';
require_once dirname( __FILE__ ) . '/../../classes/runnable/commands/php_workingcopy.php';

// The code is in extension/git_manager/classes/runnable/commands/php_workingcopy.php; this file is the entry point.
\Exponential\Command\Extension\GitManager\WorkingCopy::main( __FILE__ );
