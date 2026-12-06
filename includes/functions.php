<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | Shared helpers for request normalization and request validation.        |
 +-------------------------------------------------------------------------+
 */

if (!defined('APCUPSD_HOST_TEMPLATE_HASH')) {
	define('APCUPSD_HOST_TEMPLATE_HASH', '2107af603fd8dc27ea3f2cc2234eb7b9');
}

/**
 * Determines whether this plugin's APC UPS Host Template has been
 * imported into Cacti, by looking up its well-known template hash.
 * Called from poller_apcupsd.php and upses.php to decide whether the
 * host template still needs importing before proceeding.
 *
 * @return bool True when a host_template row with this plugin's
 *              known hash exists.
 */
function apcupsd_host_template_imported(): bool {
	return (bool) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash = ?', [APCUPSD_HOST_TEMPLATE_HASH]);
}

/**
 * Whether a UPS status string reports the UPS as a slave (e.g. "ONLINE SLAVE"
 * or "SLAVEDOWN"). A slave draws power already attributed to the master UPS it
 * is attached to, so its estimated power must not be counted again in fleet
 * totals.
 *
 * @param mixed $status The apcupsd STATUS value.
 *
 * @return bool True when the status contains the SLAVE flag.
 */
function apcupsd_is_slave_status($status): bool {
	return is_string($status) && stripos($status, 'SLAVE') !== false;
}

/**
 * Estimates a UPS's real output power in watts as
 * nominal power x load percent / 100, for UPSes that do not report a
 * measured wattage. Called from the Fleet Dashboard aggregates and the UPS
 * tables so every view derives the figure the same way.
 *
 * @param mixed $nominal_power The UPS nominal power rating in watts.
 * @param mixed $load_percent  The UPS load as a percentage of that rating.
 *
 * @return float|null The estimated watts, or null when either input is
 *                    missing, non-numeric or negative, or when the
 *                    nominal power is not a positive rating.
 */
function apcupsd_estimate_watts($nominal_power, $load_percent): ?float {
	if (!is_numeric($nominal_power) || !is_numeric($load_percent)) {
		return null;
	}

	$nominal = (float) $nominal_power;
	$load    = (float) $load_percent;

	if (!is_finite($nominal) || !is_finite($load) || $nominal <= 0 || $load < 0) {
		return null;
	}

	$watts = $nominal * $load / 100;

	return is_finite($watts) ? $watts : null;
}

/**
 * Coerces a value (int, numeric string, or otherwise) to a positive
 * integer, falling back to a caller-supplied default when the value
 * isn't a positive whole number. Called throughout this file and
 * upses.php/poller_apcupsd.php to sanitize request/config values such
 * as site ids, row limits, and ports before use in SQL or network
 * requests.
 *
 * @param mixed $value   The value to normalize.
 * @param int   $default The value to return when $value does not
 *                       normalize to a positive integer; defaults to 0.
 *
 * @return int The normalized positive integer, or (int)$default.
 */
function apcupsd_normalize_positive_int($value, $default = 0): int {
	if (is_int($value)) {
		$normalized = $value;
	} elseif (is_string($value) && preg_match('/^[0-9]+$/', $value)) {
		$normalized = (int)$value;
	} else {
		$normalized = 0;
	}

	if ($normalized > 0) {
		return $normalized;
	}

	return (int)$default;
}

/**
 * Coerces a configured timeout to whole seconds between 1 and 120, falling
 * back to a default when the value is not a positive number. Used for the
 * per-UPS timeout of the apcupsd and NUT collectors so a blank, zero or
 * absurd value can neither disable the timeout nor stall the poller.
 *
 * @param mixed $value   The configured timeout in seconds.
 * @param int   $default The timeout to use when $value is not a positive number.
 *
 * @return int The timeout in seconds, from 1 to 120.
 */
function apcupsd_normalize_timeout($value, $default = 5): int {
	$seconds = apcupsd_normalize_positive_int($value, (int) $default);

	return max(1, min(120, $seconds));
}

/**
 * Builds the host-table availability settings that let Cacti own an
 * apcupsd or NUT UPS device's up/down status with a TCP ping of its
 * service host and port, instead of the plugin writing host.status (which
 * flapped against Cacti's own polling). Shared by the poller, which uses
 * it when creating and upgrading devices, and the UPS edit form, which
 * uses it to keep an existing device's check aligned with the service.
 *
 * @param mixed $hostname The UPS's service hostname; 'localhost' is used when blank.
 * @param mixed $port     The UPS's service port, used as the TCP ping port.
 * @param mixed $timeout  The per-UPS timeout in seconds; the ping timeout is derived from it.
 *
 * @return array The host columns: hostname, availability_method, ping_method, ping_port, ping_timeout.
 */
function apcupsd_device_availability_fields($hostname, $port, $timeout): array {
	return [
		'hostname'            => ($hostname != '' ? $hostname : 'localhost'),
		'availability_method' => 3,                               // AVAIL_PING
		'ping_method'         => 3,                               // PING_TCP
		'ping_port'           => (int) $port,
		'ping_timeout'        => max(1, (int) $timeout) * 1000,
	];
}

/**
 * Builds a SQL condition restricting results to a single site id, when
 * one is given. Called from upses.php's list/autocomplete queries to
 * optionally scope UPS devices to a specific site.
 *
 * @param mixed $site_id The candidate site id to filter by.
 *
 * @return string The 'site_id = N' condition, or '' when $site_id
 *                doesn't normalize to a positive integer.
 */
function apcupsd_get_site_sql_where($site_id): string {
	$site_id = apcupsd_normalize_positive_int($site_id, 0);

	if ($site_id > 0) {
		return 'site_id = ' . $site_id;
	}

	return '';
}

/**
 * Normalizes a requested autocomplete result-row limit to a positive
 * integer, defaulting to 1 when the given value is invalid. Called
 * from upses.php's AJAX autocomplete handler to bound the number of
 * rows returned.
 *
 * @param mixed $rows The requested row limit.
 *
 * @return int The normalized row limit, defaulting to 1.
 */
function apcupsd_get_autocomplete_rows_limit($rows): int {
	return apcupsd_normalize_positive_int($rows, 1);
}

if (!defined('APCUPSD_GRAPH_CHECK_INTERVAL')) {
	define('APCUPSD_GRAPH_CHECK_INTERVAL', 86400);
}

if (!defined('APCUPSD_GRAPH_LOCK')) {
	define('APCUPSD_GRAPH_LOCK', 'cacti.apcupsd.graphs');
}

// Graph creation runs for every UPS of a collector; an entry older than this is abandoned.
if (!defined('APCUPSD_GRAPH_LOCK_TIMEOUT')) {
	define('APCUPSD_GRAPH_LOCK_TIMEOUT', 3600);
}

/**
 * Which registry API this Cacti offers: 'ensure' on 1.2.32 and later 1.2.x,
 * whose cacti_process_registry_ensure_table() converts the table itself;
 * 'hostname' on 1.3.0 (Cacti/cacti#9353), whose upgrade converts the table
 * and whose register_process() records the registering host so its poller
 * maintenance can prune the entry of a crashed holder; '' on older Cacti.
 * Unit tests set $GLOBALS['apcupsd_task_registry_api'] to pose as another
 * Cacti.
 *
 * @return string
 */
function apcupsd_task_registry_api(): string {
	return $GLOBALS['apcupsd_task_registry_api'] ?? (function_exists('cacti_process_registry_ensure_table') ? 'ensure' : (function_exists('cacti_process_registry_hostname') ? 'hostname' : ''));
}

/**
 * Whether this Cacti's register_process() inserts with INSERT IGNORE and
 * reports whether its insert won.
 *
 * @return bool
 */
function apcupsd_task_registry_core(): bool {
	return apcupsd_task_registry_api() !== '';
}

/**
 * Whether the process registry can admit exactly one holder of a task across
 * a database cluster.
 *
 * @return bool
 */
function apcupsd_task_registry_ready(): bool {
	if (apcupsd_task_registry_api() === 'ensure') {
		return (bool) cacti_process_registry_ensure_table();
	}

	// Cacti 1.3.0 once its upgrade converted the table, or 1.2.29 to 1.2.31 once an administrator did as the README describes
	return apcupsd_task_registry_converted();
}

/**
 * Whether the processes table is InnoDB with the unique `task` key, the check
 * the README gives. The answer is kept for the life of the process in
 * $GLOBALS['apcupsd_task_registry_converted'], which unit tests unset.
 *
 * @return bool
 */
function apcupsd_task_registry_converted(): bool {
	if (!isset($GLOBALS['apcupsd_task_registry_converted'])) {
		$table = db_fetch_row("SELECT t.ENGINE AS engine,
			(SELECT COUNT(*)
				FROM information_schema.STATISTICS AS s
				WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
				AND s.TABLE_NAME = t.TABLE_NAME
				AND s.INDEX_NAME = 'task'
				AND s.NON_UNIQUE = 0) AS task_key
			FROM information_schema.TABLES AS t
			WHERE t.TABLE_SCHEMA = SCHEMA()
			AND t.TABLE_NAME = 'processes'");

		$engine   = is_array($table) ? (string) ($table['engine'] ?? '') : '';
		$task_key = is_array($table) ? (int) ($table['task_key'] ?? 0) : 0;

		$GLOBALS['apcupsd_task_registry_converted'] = strcasecmp($engine, 'InnoDB') === 0 && $task_key === 3;
	}

	return $GLOBALS['apcupsd_task_registry_converted'];
}

/**
 * Register this process as the holder of a task, and remember the row it
 * won by its id, which apcupsd_task_unlock() releases. A pid alone does not
 * name the row: once this entry expired, a successor on another collector
 * may run under the same numeric pid.
 *
 * @param string $task    Task name, unique among apcupsd tasks.
 * @param int    $taskid  Task id.
 * @param int    $timeout Seconds after which the entry counts as abandoned.
 *
 * @return bool True only when this insert won and its row is still there.
 */
function apcupsd_task_register(string $task, int $taskid, int $timeout): bool {
	$pid = (int) getmypid();

	if (apcupsd_task_registry_core()) {
		$won = (bool) register_process('apcupsd', $task, $taskid, $pid, $timeout);
	} else {
		db_execute_prepared('INSERT IGNORE INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update)
			VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
			['apcupsd', $task, $taskid, $pid, $timeout]);

		$won = db_affected_rows() > 0;
	}

	if (!$won) {
		return false;
	}

	// The unique task key makes the row of this task and pid the one just inserted
	$id = (int) db_fetch_cell_prepared('SELECT id
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?
		AND pid = ?',
		['apcupsd', $task, $taskid, $pid]);

	if ($id <= 0) {
		return false;
	}

	$GLOBALS['apcupsd_task_lock_ids'][$task][$taskid] = $id;

	return true;
}

/**
 * A bare signal-0 probe of a process on this host, where EPERM also means
 * running. cacti_process_signalable() is not used, as not every Cacti
 * version counts EPERM as running. Without posix_kill() nothing can be shown
 * to have exited, so the process counts as running.
 *
 * @param int $pid The process id.
 *
 * @return bool
 */
function apcupsd_task_pid_signalable(int $pid): bool {
	return !function_exists('posix_kill') || posix_kill($pid, 0) || posix_get_last_error() === 1;
}

/**
 * Hold an apcupsd task in Cacti's process registry instead of a named lock.
 *
 * GET_LOCK() belongs to one database server, so two Galera nodes can grant
 * the same lock (Cacti/plugin_syslog#502). Once the registry is an InnoDB
 * table with a unique task key, only one insert of a task wins across the
 * cluster. Until then the caller keeps its named lock.
 *
 * register_process_start() is not used: it treats a holder running another
 * script as dead and takes over, and signals a holder that outlives its
 * timeout. Here a holder is never signalled. An entry older than $timeout
 * seconds is retired, so $timeout must exceed the longest legitimate run,
 * except that with $pid_is_local an expired entry is kept while its process
 * still runs.
 *
 * $pid_is_local is only for tasks that run from the command line and whose
 * $taskid is this host's poller id: the entry's pid then names a process on
 * this host and can be probed here. A task a web request can take keeps the
 * expiry on age alone, because a PHP-FPM worker's pid outlives the request.
 *
 * @param string $task         Task name, unique among apcupsd tasks.
 * @param int    $taskid       Task id.
 * @param int    $wait         Seconds to wait for another holder; 0 tries once.
 * @param int    $timeout      Seconds after which the entry counts as abandoned.
 * @param bool   $pid_is_local Retire an expired entry only once its process
 *                             has exited.
 *
 * @return bool|null Whether the task was acquired, or null when the caller
 *                   must use its named lock.
 */
function apcupsd_task_lock(string $task, int $taskid, int $wait, int $timeout, bool $pid_is_local = false): ?bool {
	if (!apcupsd_task_registry_ready()) {
		return null;
	}

	$clock    = $GLOBALS['apcupsd_task_lock_clock'] ?? 'apcupsd_task_lock_clock';
	$deadline = $clock(0) + $wait;

	while (true) {
		if (apcupsd_task_register($task, $taskid, $timeout)) {
			return true;
		}

		if ($pid_is_local) {
			$holder = db_fetch_row_prepared('SELECT id, pid
				FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['apcupsd', $task, $taskid]);

			$swept = isset($holder['id'], $holder['pid']) && !apcupsd_task_pid_signalable((int) $holder['pid'])
				&& db_execute_prepared('DELETE FROM processes
					WHERE id = ?
					AND tasktype = ?
					AND taskname = ?
					AND taskid = ?
					AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
					[(int) $holder['id'], 'apcupsd', $task, $taskid]);
		} else {
			$swept = db_execute_prepared('DELETE FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['apcupsd', $task, $taskid]);
		}

		if ($swept && db_affected_rows() > 0 && apcupsd_task_register($task, $taskid, $timeout)) {
			return true;
		}

		if ($clock(0) >= $deadline) {
			return false;
		}

		$clock(250000);
	}
}

/**
 * Pause, then read the time, for apcupsd_task_lock(). Unit tests put a fake
 * clock in $GLOBALS['apcupsd_task_lock_clock'] so a wait costs no real time.
 *
 * @param int $usec Microseconds to pause; 0 only reads the time.
 *
 * @return float The current Unix time.
 */
function apcupsd_task_lock_clock(int $usec): float {
	usleep($usec);

	return microtime(true);
}

/**
 * Release a task taken by apcupsd_task_lock(). Only the row this process won
 * is removed, by its id, so a holder whose entry was retired cannot release
 * its successor, even one running under the same numeric pid elsewhere.
 *
 * @param string $task   Task name passed to apcupsd_task_lock().
 * @param int    $taskid Task id passed to apcupsd_task_lock().
 *
 * @return void
 */
function apcupsd_task_unlock(string $task, int $taskid): void {
	$id = $GLOBALS['apcupsd_task_lock_ids'][$task][$taskid] ?? 0;

	unset($GLOBALS['apcupsd_task_lock_ids'][$task][$taskid]);

	if ($id > 0) {
		db_execute_prepared('DELETE FROM processes
			WHERE id = ?
			AND tasktype = ?
			AND taskname = ?
			AND taskid = ?',
			[$id, 'apcupsd', $task, $taskid]);
	}
}

/**
 * Acquires the lock that serializes graph creation for UPS devices, so the
 * poller's graph check and the UPSes page's Run Graph Automation action never
 * create the same graphs at the same time. Callers point the connection at
 * the main database, so the lock is shared by every data collector.
 *
 * The lock is the `graphs` task of Cacti's process registry when the
 * registry is cluster-safe (see apcupsd_task_lock()), and otherwise the
 * MySQL/MariaDB named lock it has always been. Either way it is one lock for
 * all collectors (task id 0), and it expires on age alone, as the web page
 * can take it and a remote collector's pid is not on the main server.
 *
 * @param int $timeout Seconds to wait for the lock; 0 returns immediately.
 *
 * @return bool True when the lock was acquired.
 */
function apcupsd_graph_lock(int $timeout = 0): bool {
	$registered = apcupsd_task_lock('graphs', 0, $timeout, APCUPSD_GRAPH_LOCK_TIMEOUT);
	$locked     = $registered ?? (int) db_fetch_cell_prepared('SELECT GET_LOCK(?, ?)', [APCUPSD_GRAPH_LOCK, $timeout]) === 1;

	if ($locked) {
		$GLOBALS['apcupsd_graph_lock_registered'] = $registered !== null;
	}

	return $locked;
}

/**
 * Releases the lock taken by apcupsd_graph_lock().
 *
 * @return void
 */
function apcupsd_graph_unlock(): void {
	if (!empty($GLOBALS['apcupsd_graph_lock_registered'])) {
		apcupsd_task_unlock('graphs', 0);
	} else {
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [APCUPSD_GRAPH_LOCK]);
	}

	unset($GLOBALS['apcupsd_graph_lock_registered']);
}

/**
 * Whether the periodic check for missing UPS graphs is due, given when it
 * last ran. A missing, non-numeric or future timestamp counts as due so a
 * fresh install or a clock change cannot postpone the check indefinitely.
 *
 * @param mixed $last_run The unix time of the last check, as stored.
 * @param int   $now      The current unix time.
 * @param int   $interval The minimum number of seconds between checks.
 *
 * @return bool True when the check should run now.
 */
function apcupsd_graph_check_due($last_run, int $now, int $interval = APCUPSD_GRAPH_CHECK_INTERVAL): bool {
	if (!is_numeric($last_run) || (int) $last_run <= 0 || (int) $last_run > $now) {
		return true;
	}

	return ($now - (int) $last_run) >= $interval;
}

/**
 * Creates the graphs a UPS's Cacti Device is missing. Every Graph Template
 * associated with the device that has no graph yet is first validated with
 * Cacti's test_data_sources(), the same check graph automation uses, and
 * only created with create_complete_graph_from_template() when its data
 * sources return valid data for this device. Templates whose data the UPS
 * does not report are skipped, so they are tried again on the next check.
 *
 * @param int $host_id The Cacti Device linked to the UPS.
 *
 * @return array{created: int, skipped: int, details: string[]} The number of
 *                                                              graphs created and templates skipped, and a message for each one.
 */
function apcupsd_create_missing_graphs(int $host_id): array {
	$result = ['created' => 0, 'skipped' => 0, 'details' => []];

	if ($host_id <= 0) {
		return $result;
	}

	$graph_templates = db_fetch_assoc_prepared('SELECT gt.id, gt.name
		FROM graph_templates AS gt
		INNER JOIN host_graph AS hg
		ON gt.id = hg.graph_template_id
		WHERE hg.host_id = ?
		AND gt.id NOT IN (
			SELECT gl.graph_template_id
			FROM graph_local AS gl
			WHERE gl.host_id = ?
		)
		ORDER BY gt.name',
		[$host_id, $host_id]);

	if (!cacti_sizeof($graph_templates)) {
		return $result;
	}

	foreach ($graph_templates as $graph_template) {
		$graph_template_id = (int) $graph_template['id'];

		if (!test_data_sources($graph_template_id, $host_id)) {
			$message = sprintf('Device[%d] Graph Template[%d] \'%s\' skipped, its data sources returned no valid data', $host_id, $graph_template_id, $graph_template['name']);

			cacti_log('NOTE: ' . $message, false, 'APCUPSD', POLLER_VERBOSITY_MEDIUM);

			$result['skipped']++;
			$result['details'][] = $message;

			continue;
		}

		// Validation can take a while, so recheck right before creating in case the graph was added meanwhile
		if (db_fetch_cell_prepared('SELECT id FROM graph_local WHERE graph_template_id = ? AND host_id = ? LIMIT 1', [$graph_template_id, $host_id])) {
			continue;
		}

		$suggested_values = [];

		$graph = create_complete_graph_from_template($graph_template_id, $host_id, [], $suggested_values);

		if (!is_array($graph) || empty($graph['local_graph_id'])) {
			$message = sprintf('Device[%d] Graph Template[%d] \'%s\' graph creation failed', $host_id, $graph_template_id, $graph_template['name']);

			cacti_log('WARNING: ' . $message, false, 'APCUPSD');

			$result['skipped']++;
			$result['details'][] = $message;

			continue;
		}

		if (isset($graph['local_data_id']) && is_array($graph['local_data_id'])) {
			foreach ($graph['local_data_id'] as $local_data_id) {
				push_out_host($host_id, (int) $local_data_id);
			}
		}

		$message = sprintf('Device[%d] Graph[%d] created from Graph Template[%d] \'%s\'', $host_id, $graph['local_graph_id'], $graph_template_id, $graph_template['name']);

		cacti_log('NOTE: ' . $message, false, 'APCUPSD');

		$result['created']++;
		$result['details'][] = $message;
	}

	return $result;
}

/**
 * Creates any missing graphs for the Cacti Devices of the enabled UPSes on a
 * poller, via apcupsd_create_missing_graphs(). Called by poller_apcupsd.php
 * once a day and when it is run with --graphs.
 *
 * @param int $poller_id The data collector whose UPSes are checked.
 *
 * @return array{devices: int, created: int, skipped: int, details: string[]}
 *                                                                            Totals for the run, with a message for each graph created or
 *                                                                            template skipped.
 */
function apcupsd_check_ups_graphs(int $poller_id): array {
	$totals = ['devices' => 0, 'created' => 0, 'skipped' => 0, 'details' => []];

	$host_ids = db_fetch_assoc_prepared("SELECT DISTINCT h.id
		FROM apcupsd_ups AS ups
		INNER JOIN host AS h
		ON h.id = ups.host_id
		WHERE ups.enabled = 'on'
		AND ups.poller_id = ?
		ORDER BY h.id",
		[$poller_id]);

	if (!cacti_sizeof($host_ids)) {
		return $totals;
	}

	foreach ($host_ids as $row) {
		$result = apcupsd_create_missing_graphs((int) $row['id']);

		$totals['devices']++;
		$totals['created'] += $result['created'];
		$totals['skipped'] += $result['skipped'];
		$totals['details'] = array_merge($totals['details'], $result['details']);
	}

	return $totals;
}

/**
 * Runs the graph check for a data collector when it is due (once a day) or
 * forced with --graphs. Called at the end of each poller_apcupsd.php run.
 *
 * Graph definitions only exist in the main database, so a remote collector
 * switches to the main database for the run: templates are read and graphs
 * created there, and push_out_host() syncs the new data sources back to the
 * collector. Data source validation still happens on the collector, because
 * test_data_sources() runs ss_upsd.php locally against the stats this
 * collector gathered. The last-run time is also kept in the main database,
 * where the settings sync to collectors cannot reset it. A remote collector
 * without a main database connection skips the check.
 *
 * The due check and graph creation run under apcupsd_graph_lock(), so
 * overlapping poller cycles, several collectors and concurrent --graphs runs
 * cannot create duplicate graphs. A scheduled check that finds the lock taken
 * is skipped; a forced one waits for it.
 *
 * @param int  $poller_id The data collector whose UPSes are checked.
 * @param bool $forced    True for --graphs, which ignores the daily schedule.
 *
 * @return array{devices: int, created: int, skipped: int, details: string[]}|null
 *                                                                                 The run's totals and messages, or null when the check did not run.
 */
function apcupsd_run_graph_check(int $poller_id, bool $forced): ?array {
	global $config, $remote_db_cnn_id;

	$remote = $poller_id > 1;

	if ($remote) {
		if (!is_object($remote_db_cnn_id) || ($config['connection'] ?? '') != 'online') {
			cacti_log('NOTE: Graph check skipped, the data collector is not connected to the main Cacti database', false, 'APCUPSD', POLLER_VERBOSITY_MEDIUM);

			return null;
		}

		db_switch_remote_to_main();
	}

	try {
		if (!apcupsd_graph_lock($forced ? 300 : 0)) {
			cacti_log('NOTE: Graph check skipped, another graph check is already running', false, 'APCUPSD', POLLER_VERBOSITY_MEDIUM);

			return null;
		}

		try {
			$option = 'apcupsd_graph_check_' . $poller_id;

			if (!$forced && !apcupsd_graph_check_due(read_config_option($option, true), time())) {
				return null;
			}

			set_config_option($option, time());

			return apcupsd_check_ups_graphs($poller_id);
		} finally {
			apcupsd_graph_unlock();
		}
	} finally {
		if ($remote) {
			db_switch_main_to_local();
		}
	}
}
