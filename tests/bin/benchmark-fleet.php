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


// Opt in from a disposable Cacti checkout. Never create real devices or graphs.
if (PHP_SAPI !== 'cli' || !in_array(getenv('UPS_BENCH_HOSTS'), ['10', '100', '1000'], true)) {
	exit(1);
}

require_once dirname(__DIR__, 4) . '/include/cli_check.php';
require_once $config['library_path'] . '/rrd.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/dashboard.php';

/**
 * Create one graph interval at a time with distinct values. Using two files
 * prevents a constant result from passing as a correct fleet average.
 *
 * @param string $path Private path for the new archive.
 * @param int $start First timestamp in seconds.
 * @param int $load Percentage to store.
 *
 * @return void
 */
function apcupsd_benchmark_archive(string $path, int $start, int $load): void {
	$rrdtool = read_config_option('path_rrdtool');
	$commands = [
		['create', $path, '--start', (string) $start, '--step', '300', 'DS:loadpct:GAUGE:600:0:100',
			'RRA:AVERAGE:0.5:1:12', 'RRA:MIN:0.5:1:12', 'RRA:MAX:0.5:1:12'],
		['update', $path, ($start + 300) . ':' . $load, ($start + 600) . ':' . $load]
	];

	foreach ($commands as $args) {
		$process = proc_open([$rrdtool, ...$args], [], $pipes);

		if (!$process || proc_close($process) !== 0) {
			throw new RuntimeException('RRDtool fixture creation failed');
		}
	}
}

/**
 * Shadow only the tables used by the fleet lookup. The command owns the
 * connection, so all fixture rows disappear on exit, even after an exception.
 *
 * @param PDO $db Local Cacti connection.
 * @param int $hosts Number of devices to seed.
 *
 * @return void
 */
function apcupsd_benchmark_hosts(PDO $db, int $hosts): void {
	$db->exec("CREATE TEMPORARY TABLE apcupsd_ups (host_id INT PRIMARY KEY, enabled CHAR(2) DEFAULT 'on')");
	$db->exec('CREATE TEMPORARY TABLE data_local (id INT PRIMARY KEY, host_id INT UNIQUE)');
	$db->exec('CREATE TEMPORARY TABLE data_template_rrd (local_data_id INT PRIMARY KEY, data_source_name VARCHAR(20))');
	$db->exec('CREATE TEMPORARY TABLE data_template_data (local_data_id INT PRIMARY KEY, name VARCHAR(32), data_source_path VARCHAR(128), data_source_profile_id INT)');

	$ups = $db->prepare('INSERT INTO apcupsd_ups (host_id) VALUES (?)');
	$local = $db->prepare('INSERT INTO data_local VALUES (?, ?)');
	$rrd = $db->prepare("INSERT INTO data_template_rrd VALUES (?, 'loadpct')");
	$path = $db->prepare("INSERT INTO data_template_data VALUES (?, 'load', ?, 1)");

	for ($id = 1; $id <= $hosts; $id++) {
		$ups->execute([$id]);
		$local->execute([$id, $id]);
		$rrd->execute([$id]);
		$path->execute([$id, "$id.rrd"]);
	}
}

/**
 * Keep the explicit fixture window when the dashboard initializes.
 *
 * @return void
 */
function initialize_timespan(): void {}

$hosts = (int) getenv('UPS_BENCH_HOSTS');
$db = db_current_connection(false);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
apcupsd_benchmark_hosts($db, $hosts);
$start = intdiv(time(), 300) * 300 - 900;
$_SESSION['sess_current_timespan_begin_now'] = $start;
$_SESSION['sess_current_timespan_end_now'] = $start + 600;
$GLOBALS['apcupsd_dashboard_allowed_sql'] = '';
$config['force_storage_location_local'] = true;
$config['config_options_array']['boost_rrd_update_enable'] = '';
$directory = sys_get_temp_dir() . '/apcupsd-' . bin2hex(random_bytes(10));

if (!mkdir($directory, 0700)) {
	throw new RuntimeException('Cannot create private RRD directory');
}

$config['rra_path'] = $directory;
$config['config_options_array']['path_cactilog'] = "$directory/fetch.log";
$config['config_options_array']['log_destination'] = 1;
$config['config_options_array']['log_verbosity'] = POLLER_VERBOSITY_DEBUG;

try {
	apcupsd_benchmark_archive("$directory/1.rrd", $start, 20);
	apcupsd_benchmark_archive("$directory/2.rrd", $start, 80);

	for ($id = 3; $id <= $hosts; $id++) {
		if (!copy($directory . '/' . ($id % 2 + 1) . '.rrd', "$directory/$id.rrd")) {
			throw new RuntimeException('Cannot copy RRD fixture');
		}
	}

	foreach (['cold', 'warm'] as $pass) {
		file_put_contents("$directory/fetch.log", '');
		$before = $db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
		$time = hrtime(true);
		$stats = apcupsd_fleet_rrd_stats('load_percent');
		$ms = (hrtime(true) - $time) / 1000000;
		$queries = $db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1) - $before;

		$fetches = substr_count(file_get_contents("$directory/fetch.log"), 'CACTI2RRD: ' . read_config_option('path_rrdtool') . ' fetch ');

		if ($fetches !== ($pass === 'cold' ? 3 * $hosts : 0)) {
			throw new RuntimeException("Unexpected $pass fetch count: $fetches. Check the RRD profile and local debug logging.");
		}

		if ($stats !== ['min' => 20.0, 'avg' => 50.0, 'max' => 80.0]) {
			throw new RuntimeException('Unexpected load statistics: ' . json_encode($stats));
		}

		printf("%d hosts %s: %.2f ms, %d SELECTs, %d RRD fetches, %.2f MiB process peak\n", $hosts, $pass, $ms, $queries, $fetches, memory_get_peak_usage(true) / 1048576);
	}
} finally {
	if (is_file("$directory/fetch.log")) {
		unlink("$directory/fetch.log");
	}

	foreach (glob($directory . '/*.rrd') as $file) {
		unlink($file);
	}

	rmdir($directory);
}
