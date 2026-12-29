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

// The holder renews its entry before each UPS it works on, so an entry not renewed for this long is abandoned.
if (!defined('APCUPSD_GRAPH_LOCK_TIMEOUT')) {
	define('APCUPSD_GRAPH_LOCK_TIMEOUT', 600);
}

/**
 * Which host-aware registry this Cacti offers: 'hostname' on 1.3.0
 * (Cacti/cacti#9353), whose upgrade converts the table and whose
 * register_process() records the registering host, so poller maintenance
 * prunes only the rows its own host registered; 'ensure' on a 1.2.x release
 * that has the same host-aware registry (Cacti/cacti#9360) and converts the
 * table on demand with cacti_process_registry_ensure_table(); '' otherwise.
 * On 1.2.32 without Cacti/cacti#9360, one host's maintenance removes another
 * host's live entry, so the registry can not keep a task to one holder
 * across hosts and '' is reported. Unit tests set
 * $GLOBALS['apcupsd_task_registry_api'] to pose as another Cacti.
 *
 * @return string
 */
function apcupsd_task_registry_api(): string {
	return $GLOBALS['apcupsd_task_registry_api'] ?? apcupsd_task_registry_api_of(function_exists('cacti_process_registry_hostname'), function_exists('cacti_process_registry_ensure_table'));
}

/**
 * The registry API apcupsd_task_registry_api() reports for a Cacti that does
 * or does not offer cacti_process_registry_hostname() ($host_aware) and
 * cacti_process_registry_ensure_table() ($ensure).
 *
 * @param bool $host_aware Whether the registry records each row's host.
 * @param bool $ensure     Whether the table is converted on demand.
 *
 * @return string
 */
function apcupsd_task_registry_api_of(bool $host_aware, bool $ensure): string {
	if (!$host_aware) {
		return '';
	}

	return $ensure ? 'ensure' : 'hostname';
}

/**
 * Whether the process registry can admit exactly one holder of a task across
 * the Cacti hosts and database nodes: a host-aware registry whose table is
 * InnoDB with the unique task key.
 *
 * @return bool
 */
function apcupsd_task_registry_ready(): bool {
	$api = apcupsd_task_registry_api();

	if ($api === 'ensure') {
		return (bool) cacti_process_registry_ensure_table();
	}

	return $api === 'hostname' && apcupsd_task_registry_converted();
}

/**
 * Whether the processes table is InnoDB with the unique `task` key. The
 * answer is kept for the life of the process in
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
 * name the row: once this entry expired, a successor on another host may run
 * under the same numeric pid.
 *
 * @param string $task    Task name, unique among apcupsd tasks.
 * @param int    $taskid  Task id.
 * @param int    $timeout Seconds without renewal after which the entry counts
 *                        as abandoned.
 *
 * @return bool True only when this insert won and its row is still there.
 */
function apcupsd_task_register(string $task, int $taskid, int $timeout): bool {
	if (!register_process('apcupsd', $task, $taskid, (int) getmypid(), $timeout)) {
		return false;
	}

	// The winning insert's id on this connection, as nothing else is inserted in between.
	// Without a usable id the row can not be released safely, so it is left to expire.
	$id = db_fetch_insert_id();

	if (!is_numeric($id) || (int) $id <= 0) {
		return false;
	}

	$GLOBALS['apcupsd_task_lock_ids'][$task][$taskid] = (int) $id;

	// A fatal error or exit skips the caller's finally block, so also release on shutdown
	if (empty($GLOBALS['apcupsd_task_shutdown_registered'])) {
		$GLOBALS['apcupsd_task_shutdown_registered'] = true;

		register_shutdown_function('apcupsd_task_unlock_all');
	}

	return true;
}

/**
 * Hold an apcupsd task in Cacti's process registry instead of a named lock.
 *
 * GET_LOCK() belongs to one database server, so two Galera nodes can grant
 * the same lock (Cacti/plugin_syslog#502). In a host-aware registry whose
 * table is InnoDB with a unique task key, only one insert of a task wins
 * across the cluster. Otherwise the caller keeps its named lock.
 *
 * register_process_start() is not used: it treats a holder running another
 * script as dead and takes over, and signals a holder that outlives its
 * timeout. Here a holder is never signalled. It renews its entry with
 * apcupsd_task_renew() while it works, and an entry not renewed for
 * $timeout seconds is retired on age alone, because a web request or a
 * remote collector can hold the task and its pid can not be probed here.
 *
 * @param string $task    Task name, unique among apcupsd tasks.
 * @param int    $taskid  Task id.
 * @param int    $wait    Seconds to wait for another holder; 0 tries once.
 * @param int    $timeout Seconds without renewal after which the entry counts
 *                        as abandoned.
 *
 * @return bool|null Whether the task was acquired, or null when the caller
 *                   must use its named lock.
 */
function apcupsd_task_lock(string $task, int $taskid, int $wait, int $timeout): ?bool {
	if (!apcupsd_task_registry_ready()) {
		return null;
	}

	$clock    = $GLOBALS['apcupsd_task_lock_clock'] ?? 'apcupsd_task_lock_clock';
	$deadline = $clock(0) + $wait;

	while (true) {
		if (apcupsd_task_register($task, $taskid, $timeout)) {
			return true;
		}

		$swept = db_execute_prepared('DELETE FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND taskid = ?
			AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
			['apcupsd', $task, $taskid]);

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
 * Restart the timeout of a task this process holds, so a long run keeps its
 * entry while a holder that died is retired soon after it stopped renewing.
 * Only the row this process won is touched, by its id. If the entry outlived
 * its timeout and was retired, another process may hold the task now, so the
 * caller must stop: the row is gone and false is returned. The row is read
 * back rather than trusting the affected-row count, which is 0 for a renewal
 * within the same second.
 *
 * @param string $task   Task name passed to apcupsd_task_lock().
 * @param int    $taskid Task id passed to apcupsd_task_lock().
 *
 * @return bool Whether this process still holds the task.
 */
function apcupsd_task_renew(string $task, int $taskid): bool {
	$id = $GLOBALS['apcupsd_task_lock_ids'][$task][$taskid] ?? 0;

	if ($id <= 0) {
		return false;
	}

	$params = [$id, 'apcupsd', $task, $taskid];

	db_execute_prepared('UPDATE processes
		SET started = NOW(), last_update = NOW()
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		$params);

	return (int) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM processes
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		$params) > 0;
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
 * Release every task this process still holds. Registered as a shutdown
 * function by apcupsd_task_register(), so a holder that ends in a fatal error
 * or an exit does not keep the task until its timeout.
 *
 * @return void
 */
function apcupsd_task_unlock_all(): void {
	foreach ($GLOBALS['apcupsd_task_lock_ids'] ?? [] as $task => $ids) {
		foreach (array_keys($ids) as $taskid) {
			apcupsd_task_unlock((string) $task, (int) $taskid);
		}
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
 * all collectors (task id 0). A named lock is freed when the holder's
 * connection closes; a registry entry is released by the holder, also on
 * shutdown, and otherwise expires once the holder stops renewing it with
 * apcupsd_graph_lock_renew().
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
 * Renews the lock taken by apcupsd_graph_lock(), so a holder working through
 * many UPSes keeps it. A named lock needs no renewal. Callers stop creating
 * graphs when this returns false: the entry expired and was retired, so
 * another process may be creating them now.
 *
 * @return bool Whether this process still holds the lock.
 */
function apcupsd_graph_lock_renew(): bool {
	if (empty($GLOBALS['apcupsd_graph_lock_registered'])) {
		return true;
	}

	if (apcupsd_task_renew('graphs', 0)) {
		return true;
	}

	cacti_log('WARNING: The UPS graph creation lock expired and may be held by another process, so graph creation stopped', false, 'APCUPSD');

	return false;
}

/**
 * Keep the stored NUT and SNMP secrets of a UPS whose edit form sent them
 * back blank: the form never shows a saved secret, so blank means "unchanged".
 * A NUT password is dropped with its username, as anonymous access sends none.
 * No secret is kept when the UPS's connection changes, so a stored secret is
 * only ever used with the server it was entered for.
 *
 * @param array<string, mixed> $save   The values being saved.
 * @param array<string, mixed> $stored The UPS's stored row, or [] for a new UPS.
 *
 * @return array<string, mixed> $save with the kept secrets filled in.
 */
function apcupsd_keep_stored_secrets(array $save, array $stored): array {
	if (apcupsd_connection_changed($save, $stored)) {
		$stored = [];

		// The form sends no NUT password for the other types, so clear the stored one here.
		$save += ['nut_password' => ''];
	}

	foreach (['nut_password', 'snmp_password', 'snmp_priv_passphrase'] as $secret) {
		if (array_key_exists($secret, $save) && (string) $save[$secret] === '' && isset($stored[$secret])) {
			$save[$secret] = $stored[$secret];
		}
	}

	if (array_key_exists('nut_username', $save) && (string) $save['nut_username'] === '') {
		$save['nut_password'] = '';
	}

	return $save;
}

/**
 * Whether the form changed where, or over which protocol, a UPS's secrets are
 * sent.
 *
 * @param array<string, mixed> $save   The values being saved.
 * @param array<string, mixed> $stored The UPS's stored row, or [] for a new UPS.
 *
 * @return bool True when the connection differs from the stored one.
 */
function apcupsd_connection_changed(array $save, array $stored): bool {
	$type    = (int) ($save['type_id'] ?? 0);
	$columns = ['type_id', 'hostname', $type === 2 ? 'snmp_port' : 'port'];

	if ($type === 2) {
		$columns[] = 'snmp_version';
	} elseif ($type === 3) {
		$columns[] = 'nut_tls';
	}

	foreach ($columns as $column) {
		if ((string) ($save[$column] ?? '') !== (string) ($stored[$column] ?? '')) {
			return true;
		}
	}

	return false;
}

/**
 * The secrets that the UPS's connection uses and that were stored, but are
 * blank after apcupsd_keep_stored_secrets(), so they must be entered again.
 *
 * @param array<string, mixed> $save   The values being saved.
 * @param array<string, mixed> $stored The UPS's stored row, or [] for a new UPS.
 *
 * @return array<int, string> The secret columns to ask for.
 */
function apcupsd_missing_secrets(array $save, array $stored): array {
	$used = [];

	if ($save['type_id'] == 3 && (string) $save['nut_username'] !== '') {
		$used[] = 'nut_password';
	} elseif ($save['type_id'] == 2 && $save['snmp_version'] == 3) {
		foreach (['snmp_password' => 'snmp_auth_protocol', 'snmp_priv_passphrase' => 'snmp_priv_protocol'] as $secret => $protocol) {
			if (!in_array((string) $save[$protocol], ['', '[None]'], true)) {
				$used[] = $secret;
			}
		}
	}

	return array_values(array_filter($used, fn ($secret) => (string) $save[$secret] === '' && (string) ($stored[$secret] ?? '') !== ''));
}

/**
 * The UPS settings that the poller copies onto a linked device's availability
 * check (see apcupsd_upgrade_host_availability()) and that the edit form
 * changes. Without the rights to edit the device they must stay as stored.
 *
 * @param array<string, mixed> $save   The values being saved.
 * @param array<string, mixed> $stored The UPS's stored row.
 *
 * @return array<int, string> The changed columns.
 */
function apcupsd_device_inputs_changed(array $save, array $stored): array {
	$changed = [];

	foreach (['type_id', 'hostname', 'port', 'timeout'] as $column) {
		if ((string) ($save[$column] ?? '') !== (string) ($stored[$column] ?? '')) {
			$changed[] = $column;
		}
	}

	return $changed;
}

/**
 * Whether the current user may change a Cacti Device through the plugin:
 * linking a UPS to it, copying the UPS's settings onto it, enabling or
 * disabling it, or running its graph automation. That needs the same realm
 * as editing devices in Cacti (Sites/Devices/Data) and permission on the
 * device itself.
 *
 * @param int $host_id The Cacti Device.
 *
 * @return bool
 */
function apcupsd_user_can_edit_device(int $host_id): bool {
	return $host_id > 0 && is_realm_allowed(3) && is_device_allowed($host_id);
}

/**
 * The devices among $host_ids the current user may change, see
 * apcupsd_user_can_edit_device().
 *
 * @param array<int|string> $host_ids Cacti Device ids.
 *
 * @return array<int>
 */
function apcupsd_editable_host_ids(array $host_ids): array {
	return array_values(array_filter(array_map('intval', $host_ids), 'apcupsd_user_can_edit_device'));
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
 * The graph lock is renewed before each template, as validating one can take
 * a while, and the device is abandoned (with 'lost' set) once it is lost.
 *
 * @param int $host_id The Cacti Device linked to the UPS.
 *
 * @return array{created: int, skipped: int, details: string[], lost: bool} The
 *                                                                          number of graphs created and templates skipped, a message for each one,
 *                                                                          and whether the graph lock was lost.
 */
function apcupsd_create_missing_graphs(int $host_id): array {
	$result = ['created' => 0, 'skipped' => 0, 'details' => [], 'lost' => false];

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

	if (!is_array($graph_templates)) {
		$result['lost'] = true;

		return $result;
	}

	foreach ($graph_templates as $graph_template) {
		if (!apcupsd_graph_lock_renew()) {
			$result['lost'] = true;

			return $result;
		}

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
 * @return array{complete: bool, devices: int, created: int, skipped: int, details: string[]}
 *                                                                            Totals for the run, with a message for each graph created or
 *                                                                            template skipped.
 */
function apcupsd_check_ups_graphs(int $poller_id): array {
	$totals = ['devices' => 0, 'created' => 0, 'skipped' => 0, 'details' => [], 'complete' => true];

	$host_ids = db_fetch_assoc_prepared("SELECT DISTINCT h.id
		FROM apcupsd_ups AS ups
		INNER JOIN host AS h
		ON h.id = ups.host_id
		WHERE ups.enabled = 'on'
		AND ups.poller_id = ?
		ORDER BY h.id",
		[$poller_id]);

	if (!is_array($host_ids)) {
		$totals['complete'] = false;
		return $totals;
	}

	foreach ($host_ids as $row) {
		if (!apcupsd_graph_lock_renew()) {
			$totals['complete'] = false;

			break;
		}

		$result = apcupsd_create_missing_graphs((int) $row['id']);

		$totals['devices']++;
		$totals['created'] += $result['created'];
		$totals['skipped'] += $result['skipped'];
		$totals['details'] = array_merge($totals['details'], $result['details']);

		if ($result['lost']) {
			$totals['complete'] = false;

			break;
		}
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
 * @return array{complete: bool, devices: int, created: int, skipped: int, details: string[]}|null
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

			$pass = apcupsd_check_ups_graphs($poller_id);

			// An interrupted pass retries on the next poll, never in a tight loop.
			$pass['complete'] = $pass['complete'] && apcupsd_graph_lock_renew();

			if ($pass['complete']) {
				set_config_option($option, time());
			}

			return $pass;
		} finally {
			apcupsd_graph_unlock();
		}
	} finally {
		if ($remote) {
			db_switch_main_to_local();
		}
	}
}
