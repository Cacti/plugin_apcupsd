<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Driver\Selector;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Report\Clover;

// The installed poller boots the real Cacti CLI, which cannot share Pest's
// process with the unit doubles. Collect its own statements for the CI merge.
if (PHP_SAPI !== 'cli' || !getenv('CACTI_TEST_AUTOLOAD')) {
	exit(1);
}

require_once getenv('CACTI_TEST_AUTOLOAD');

$filter = new Filter();
$filter->includeFile(dirname(__DIR__, 2) . '/poller_apcupsd.php');
$coverage = new CodeCoverage((new Selector())->forLineCoverage($filter), $filter);
$coverage->start('installed UPS graph check');

register_shutdown_function(static function () use ($coverage) {
	$coverage->stop();
	(new Clover())->process($coverage, dirname(__DIR__, 2) . '/coverage/poller.xml');
});
