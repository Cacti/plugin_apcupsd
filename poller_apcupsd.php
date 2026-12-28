#!/usr/bin/php -q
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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

chdir(__DIR__);
chdir('../..');

require('./include/cli_check.php');

/** @var array<string,mixed> $config */
require_once($config['base_path'] . '/lib/api_automation_tools.php');
require_once($config['base_path'] . '/lib/api_automation.php');
require_once($config['base_path'] . '/lib/api_device.php');
require_once($config['base_path'] . '/lib/api_data_source.php');
require_once($config['base_path'] . '/lib/api_graph.php');
require_once($config['base_path'] . '/lib/api_tree.php');
require_once($config['base_path'] . '/lib/data_query.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/snmp.php');
require_once($config['base_path'] . '/lib/template.php');
require_once($config['base_path'] . '/lib/utility.php');
require('./plugins/apcupsd/includes/field_maps.php');
require_once('./plugins/apcupsd/includes/functions.php');
require_once('./plugins/apcupsd/includes/nut.php');
require_once('./plugins/apcupsd/includes/nis.php');

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

global $debug, $start, $force, $graphs;

$debug  = false;
$force  = false;
$graphs = false;
$start  = microtime(true);

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '-d':
			case '--debug':
				$debug = true;

				break;
			case '-f':
			case '--force':
				$force = true;

				break;
			case '-g':
			case '--graphs':
				$graphs = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit;
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit;
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . "\n\n";
				display_help();
				exit;
		}
	}
}

print 'NOTE: APCUPSD Poller Process Starting.' . PHP_EOL;

if (!function_exists('apcupsd_poller_check_upgrade')) {
	require_once($config['base_path'] . '/plugins/apcupsd/setup.php');
}

// A code update, such as a git pull, may need columns the database lacks.
if (!apcupsd_poller_check_upgrade((int) $config['poller_id'])) {
	print 'ERROR: APCUPSD database upgrade failed, see the Cacti log. UPS polling skipped.' . PHP_EOL;

	exit(1);
}

require_once __DIR__ . '/includes/collection.php';

$cycle = apcupsd_poll_cycle((int) $config['poller_id']);

// Daily maintenance (or on demand with --graphs): add graphs the UPS devices are missing
$graph_totals = apcupsd_run_graph_check((int) $config['poller_id'], $graphs);

if ($graph_totals !== null) {
	foreach ($graph_totals['details'] as $detail) {
		debug($detail);
	}

	$graph_stats = sprintf('Devices:%d Created:%d Skipped:%d', $graph_totals['devices'], $graph_totals['created'], $graph_totals['skipped']);

	printf('NOTE: Graph check %s. %s' . PHP_EOL, $graph_totals['complete'] ? 'complete' : 'interrupted', $graph_stats);

	cacti_log("APCUPSD GRAPH CHECK: $graph_stats", false, 'SYSTEM');
} elseif ($graphs) {
	print 'NOTE: Graph check did not run, see the Cacti log for the reason.' . PHP_EOL;
}

$end = microtime(true);

$cacti_stats = sprintf(
	'Time:%01.2f APCAUPSes:%d SNMPUPSes:%d NUTUPSes:%d Poller:%d Attempted:%d Succeeded:%d Failed:%d Stale:%d Oldest:%d Skipped:%d',
	$end - $start, $cycle[1], $cycle[2], $cycle[3], $config['poller_id'], $cycle['attempted'],
	$cycle['succeeded'], $cycle['failed'], $cycle['stale'], $cycle['oldest'], $cycle['skipped']
);

cacti_log("APCUPSD STATS: $cacti_stats", false, 'SYSTEM');

// log to the database
set_config_option('stats_apcupsd', $cacti_stats);

/**
 * Writes $string to standard output, prefixed with the current time and
 * 'DEBUG:', when this script was invoked with the '-d'/'--debug' option.
 * Called throughout this script's UPS-polling functions to trace
 * progress.
 *
 * @param string $string The message to print when debugging is enabled.
 *
 * @return void
 *
 * @global bool $debug Whether debug output is enabled, set from this
 *                      script's own CLI argument parsing.
 */
function debug($string): void {
	global $debug;

	if ($debug) {
		print date('H:i:s') . ' DEBUG: ' . trim($string) . PHP_EOL;
	}
}

/**
 * Prints this script's name, plugin version, and copyright banner.
 * Called from this script's own CLI argument parsing when
 * '--version'/'-V'/'-v' is passed, and from display_help() before
 * printing usage text.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to load
 *                        this plugin's setup.php if needed to determine
 *                        the plugin version.
 */
function display_version(): void {
	global $config;

	if (!function_exists('plugin_apcupsd_version')) {
		require_once($config['base_path'] . '/plugins/apcupsd/setup.php');
	}

	$info = plugin_apcupsd_version();
	print 'UPS Poller Process, Version ' . $info['version'] . ', ' . COPYRIGHT_YEARS . "\n";
}

/**
 * Prints this script's usage/help text. Called from this script's own CLI
 * argument parsing when '--help'/'-H'/'-h' is passed, or when an
 * unrecognized argument was given.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print "\nThe UPS poller process script for Cacti.\n\n";
	print "usage: \n";
	print "poller_apcupsd.php [--force] [--graphs] [--debug]\n\n";
	print "--graphs  - Also check every UPS device for missing graphs now, creating only those\n";
	print "            whose data sources return valid data.  This check otherwise runs once a day.\n";
}
