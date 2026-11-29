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

$add_devices      = true;
$host_template_id = 0;

if (!apcupsd_host_template_imported()) {
	cacti_log('NOTE: UPSD Device Package Not Imported.  Device automation will not happen until it is imported!', false, 'APCUPSD');
	$add_devices = false;
} else {
	$host_template_id = (int) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash = ?', [APCUPSD_HOST_TEMPLATE_HASH]);
}

// apcupsd upses first UPS
$upses = db_fetch_assoc_prepared('SELECT ups.*
	FROM apcupsd_ups AS ups
	WHERE type_id = 1
	AND enabled = "on"
	AND poller_id = ?',
	[$config['poller_id']]);

$apcupsd = cacti_sizeof($upses);

if ($apcupsd > 0) {
	printf('NOTE: Found %s apcupsd enabled UPS\'s' . PHP_EOL, $apcupsd);

	foreach ($upses as $ups) {
		debug(sprintf('=================== Collecting UPS Information for %s ===================', $ups['name']));

		collect_ups_data($ups);

		if ($ups['host_id'] > 0) {
			$exists = db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?', [$ups['host_id']]);

			if (!$exists) {
				$ups['host_id'] = 0;
			}
		}

		if ($ups['host_id'] > 0) {
			apcupsd_upgrade_host_availability($ups);
		}

		if ($ups['host_id'] == 0 && $add_devices) {
			add_ups_device($ups, $host_template_id);
		}
	}
} else {
	printf('NOTE: Did not find any apcupsd enabled UPS\'s' . PHP_EOL);
}

// apcupsd upses first UPS
$upses = db_fetch_assoc_prepared('SELECT *
	FROM apcupsd_ups
	WHERE type_id = 2
	AND enabled = "on"
	AND poller_id = ?',
	[$config['poller_id']]);

$snmpupses = cacti_sizeof($upses);

if ($snmpupses > 0) {
	printf('NOTE: Found %s snmp enabled UPS\'s' . PHP_EOL, $snmpupses);

	foreach ($upses as $ups) {
		debug(sprintf('=================== Collecting UPS Information for %s ===================', $ups['name']));

		$ups_up = collect_snmp_ups_data($ups);

		if ($ups['host_id'] > 0) {
			$exists = db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?', [$ups['host_id']]);

			if (!$exists) {
				$ups['host_id'] = 0;
			}
		}

		if ($ups['host_id'] == 0 && $add_devices && $ups_up) {
			add_ups_device($ups, $host_template_id, true);
		}
	}
} else {
	printf('NOTE: Did not find any snmp enabled UPS\'s' . PHP_EOL);
}

// NUT (Network UPS Tools) upses last
$upses = db_fetch_assoc_prepared('SELECT *
	FROM apcupsd_ups
	WHERE type_id = 3
	AND enabled = "on"
	AND poller_id = ?',
	[$config['poller_id']]);

$nutupses = cacti_sizeof($upses);

if ($nutupses > 0) {
	printf('NOTE: Found %s NUT enabled UPS\'s' . PHP_EOL, $nutupses);

	foreach ($upses as $ups) {
		debug(sprintf('=================== Collecting UPS Information for %s ===================', $ups['name']));

		$ups_up = collect_nut_ups_data($ups);

		if ($ups['host_id'] > 0) {
			$exists = db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?', [$ups['host_id']]);

			if (!$exists) {
				$ups['host_id'] = 0;
			}
		}

		if ($ups['host_id'] > 0) {
			apcupsd_upgrade_host_availability($ups);
		}

		if ($ups['host_id'] == 0 && $add_devices && $ups_up) {
			add_ups_device($ups, $host_template_id);
		}
	}
} else {
	printf('NOTE: Did not find any NUT enabled UPS\'s' . PHP_EOL);
}

// Daily maintenance (or on demand with --graphs): add graphs the UPS devices are missing
$graph_check_option = 'apcupsd_graph_check_' . $config['poller_id'];

if ($graphs || apcupsd_graph_check_due(read_config_option($graph_check_option, true), time())) {
	// Record the run first so an overlapping poller cycle does not start a second check
	set_config_option($graph_check_option, time());

	$graph_totals = apcupsd_check_ups_graphs((int) $config['poller_id']);

	$graph_stats = sprintf('Devices:%d Created:%d Skipped:%d', $graph_totals['devices'], $graph_totals['created'], $graph_totals['skipped']);

	printf('NOTE: Graph check complete. %s' . PHP_EOL, $graph_stats);

	cacti_log("APCUPSD GRAPH CHECK: $graph_stats", false, 'SYSTEM');
}

$end = microtime(true);

$cacti_stats = sprintf(
	'Time:%01.2f APCAUPSes:%s SNMPUPSes:%s NUTUPSes:%s',
	$end - $start,
	$apcupsd, $snmpupses, $nutupses
);

cacti_log("APCUPSD STATS: $cacti_stats", false, 'SYSTEM');

// log to the database
set_config_option('stats_apcupsd', $cacti_stats);

/**
 * Creates a new Cacti device for a discovered UPS (apcupsd-based or
 * NUT-based UPSes get a local device, SNMP-based UPSes use the
 * type-appropriate api_device_save() parameters),
 * links it back to the apcupsd_ups row, and triggers device automation.
 * Called from this script's main flow for each enabled UPS that doesn't
 * yet have an associated host_id.
 *
 * @param array $ups              The apcupsd_ups row for the UPS being
 *                                added as a device.
 * @param int   $host_template_id The host template id to apply to the
 *                                new device.
 * @param bool  $force_up         For SNMP-based UPSes, whether to force
 *                                the new device's status to Up
 *                                immediately after creation; defaults
 *                                to false.
 *
 * @return void
 */
function add_ups_device($ups, $host_template_id, $force_up = false): void {
	$save = [];

	if ($ups['type_id'] != 2) {
		// apcupsd and NUT UPSes are polled over TCP, so let Cacti own the linked
		// device's up/down status with a TCP ping of the service host/port. That
		// keeps any thold/monitor alerting that follows the device status driven by
		// Cacti's native up/down handling instead of being written from this poller.
		$avail = apcupsd_device_availability_fields($ups['hostname'], $ups['port'], $ups['timeout']);

		$host_id = api_device_save(0, $host_template_id, $ups['name'], $avail['hostname'], // id, template_id, description, hostname
			'', 0, '', '',                                   // snmp community, snmp_version, snmp_username, snmp_password
			161, 500, '', $avail['availability_method'],     // snmp_port, snmp_timeout, disabled, availability_method
			$avail['ping_method'], $avail['ping_port'], $avail['ping_timeout'], 1, $ups['description'], // ping_method, ping_port, ping_timeout, ping_retries, notes
			'', '', '', '', '',                              // snmp_auth_protocol, snmp_prive_passphrase, snmp_priv_protocol, snmp_context, snmp_engine_id
			10, 1, $ups['poller_id'],                        // max_oids, device_threads, poller_id
			$ups['site_id'], '', '', 0);                     // site_id, external_id, location, bulk_walk_size
	} else {
		$host_id = api_device_save(0, $host_template_id, $ups['name'], $ups['hostname'], // id, template_id, description, hostname
			$ups['snmp_community'], $ups['snmp_version'], $ups['snmp_username'], $ups['snmp_password'], // snmp community, snmp_version, snmp_username, snmp_password
			$ups['snmp_port'], $ups['snmp_timeout'], '', 2,                   // snmp_port, snmp_timeout, disabled, availability_method
			0, 0, $ups['snmp_timeout'], 1, $ups['description'], // ping_method, ping_port, ping_timeout, print_retries, notes
			$ups['snmp_auth_protocol'], $ups['snmp_priv_passphrase'], $ups['snmp_priv_protocol'], $ups['snmp_context'], $ups['snmp_engine_id'], // snmp_auth_protocol, snmp_prive_passphrase, snmp_priv_protocol, snmp_context, snmp_engine_id
			10, 1, $ups['poller_id'],          // max_oids, device_threads, poller_id
			$ups['site_id'], '', '', 0);       // site_id, external_id, location, bulk_walk_size

		if ($force_up && $host_id) {
			db_execute_prepared('UPDATE host SET status = 3 WHERE id = ?', [$host_id]);
		}
	}

	if ($host_id > 0) {
		db_execute_prepared('UPDATE apcupsd_ups
			SET host_id = ?
			WHERE id = ?',
			[$host_id, $ups['id']]);

		automation_update_device($host_id);
	}
}

/**
 * Polls a single SNMP-based UPS by fetching each configured OID from the
 * global $ups_database mapping, translating enum values, normalizing a
 * few special columns (LASTSTEST, TIMELEFT/DLOWBATT, NOMPOWER/NOMOUTV),
 * remembering OIDs that returned no data as 'skipped' for next time, and
 * saving the resulting reading to apcupsd_ups_stats. Called from this
 * script's main flow for each enabled SNMP-type UPS.
 *
 * @param array $ups The apcupsd_ups row for the UPS being polled.
 *
 * @return bool True when the UPS responded and a reading was recorded;
 *              false when the UPS did not respond to the initial system
 *              uptime probe.
 *
 * @global array  $ups_database Map of apcupsd/SNMP field keys to their
 *                               db_column/snmp_ci/snmp_enum metadata,
 *                               defined in includes/field_maps.php, used to drive
 *                               which OIDs are polled and how they're
 *                               stored.
 * @global string $snmp_error   Reserved/declared for parity with other
 *                               SNMP-polling functions; not used
 *                               directly here.
 */
function collect_snmp_ups_data($ups): bool {
	global $ups_database, $snmp_error;

	$start = time();
	$save  = [];

	$save['ups_id']       = $ups['id'];
	$save['ups_date']     = date('Y-m-d H:i:s');
	$save['ups_hostname'] = $ups['hostname'];
	$save['ups_version']  = '1.0 (Cacti Plugin)';
	$save['ups_cable']    = 'Ethernet Link';
	$save['ups_driver']   = 'Cacti';
	$save['ups_mode']     = 'Stand Alone';

	if ($ups['snmp_skipped'] != '') {
		$skipped = explode(',', $ups['snmp_skipped']);
	} else {
		$skipped = [];
	}

	$return_val = false;

	$value = cacti_snmp_get($ups['hostname'], $ups['snmp_community'], '.1.3.6.1.2.1.1.3.0', $ups['snmp_version'],
		$ups['snmp_username'], $ups['snmp_password'], $ups['snmp_auth_protocol'], $ups['snmp_priv_passphrase'],
		$ups['snmp_priv_protocol'], $ups['snmp_context'], $ups['snmp_port'], $ups['snmp_timeout'], 1, 'SNMP',
		$ups['snmp_engine_id']);

	if ($ups['status'] != 3) {
		$ups_down = true;
	} else {
		$ups_down = false;
	}

	if ($value > 0) {
		// UPS just came back up, retest possible snmp columns
		if (!$ups_down) {
			$skipped = [];
		}

		$return_val = true;

		db_execute_prepared('UPDATE apcupsd_ups SET status = 3, last_updated=NOW() WHERE id = ?', [$ups['id']]);

		foreach ($ups_database as $key => $data) {
			if (isset($data['snmp_ci']) && $data['snmp_ci'] != '' && $data['snmp_ci'] != 'NA' && $data['snmp_ci'] != 'UNKNOWN') {
				if ($data['snmp_ci'] == 'CURDATE' || $data['db_column'] == 'ups_date') {
					$stats[$data['db_column']] = date('Y-m-d H:i:s');
				} elseif (!cacti_sizeof($skipped) || !in_array($key, $skipped, true)) {
					$value = cacti_snmp_get($ups['hostname'], $ups['snmp_community'], $data['snmp_ci'], $ups['snmp_version'],
						$ups['snmp_username'], $ups['snmp_password'], $ups['snmp_auth_protocol'], $ups['snmp_priv_passphrase'],
						$ups['snmp_priv_protocol'], $ups['snmp_context'], $ups['snmp_port'], $ups['snmp_timeout'], 1, 'SNMP',
						$ups['snmp_engine_id']);

					debug("SNMP Check for {$data['snmp_ci']}, Key $key, DB Column: {$data['db_column']}, Rendered: $value");

					if ($value != 'U') {
						if (isset($data['snmp_enum'])) {
							if (is_numeric($value)) {
								$prevalue = $value;

								debug("------------------ UPS ENUM $key");

								if (isset($data['snmp_enum'][$value])) {
									$value = $data['snmp_enum'][$value];
								} else {
									$value = 'Unknown';
								}

								debug("------------ $prevalue ---- $value");
							} else {
								if ($value != '') { // log if $value is not empty string
									cacti_log("WARNING: SNMP Value from UPS {$ups['name']} hostname {$ups['hostname']}, for key $key, for OID {$data['snmp_ci']} returns invalid ENUM value of $value, setting skipped", false, 'APCUPSD');
								}
								$skipped[] = $key;
							}
						}

						switch($key) {
							case 'LASTSTEST':
								if ($value != '') {
									$parts                    = explode('/', $value);
									$save[$data['db_column']] = $parts[2] . '-' . $parts[0] . '-' . $parts[1] . ' 00:00:00';
								} else {
									$save[$data['db_column']] = '';
								}

								break;
							case 'TIMELEFT':
							case 'DLOWBATT':
								if (is_numeric($value)) {
									$value /= 100;
									$value /= 60;
									$save[$data['db_column']] = $value;
								} else {
									$save[$data['db_column']] = 0;
								}

								break;
							case 'NOMPOWER':
							case 'NOMOUTV':
								$parts                    = explode(' ', $value);
								$save[$data['db_column']] = $parts[0];

								break;
							default:
								$save[$data['db_column']] = $value;

								break;
						}
					} else {
						debug("SNMP Check for {$data['snmp_ci']}, Key $key, DB Column: {$data['db_column']}, Rendered: No Data, Set Skipping");

						$skipped[] = $key;
					}
				}
			}
		}

		if (cacti_sizeof($skipped)) {
			db_execute_prepared('UPDATE apcupsd_ups SET snmp_skipped = ? WHERE id = ?', [implode(',', $skipped), $ups['id']]);
		} else {
			db_execute_prepared('UPDATE apcupsd_ups SET snmp_skipped = "" WHERE id = ?', [$ups['id']]);
		}
	} else {
		db_execute_prepared('UPDATE apcupsd_ups SET status = 1, snmp_skipped = "" WHERE id = ?', [$ups['id']]);
	}

	$save['ups_end_rec'] = date('Y-m-d H:i:s');

	sql_save($save, 'apcupsd_ups_stats');

	return $return_val;
}

/**
 * Polls a single apcupsd-based UPS by asking its apcupsd server for the
 * status over the native NIS protocol (see includes/nis.php), storing the
 * values in apcupsd_ups_stats columns (per the global $ups_database mapping),
 * and leaving the linked device's up/down status to Cacti's own availability
 * check. The UPS's timeout bounds the connect and, at twice its length, the whole
 * exchange. A failure is stored in the UPS's error_message and written to the
 * Cacti log. Called from this script's main flow for each enabled
 * apcupsd-type UPS.
 *
 * @param array $ups The apcupsd_ups row for the UPS being polled.
 *
 * @return void
 *
 * @global array $ups_database Map of apcupsd field keys to their
 *                              db_column metadata, defined in
 *                              includes/field_maps.php, used to translate the
 *                              status values into database columns.
 */
function collect_ups_data($ups): void {
	global $ups_database;

	$result = apcupsd_nis_query($ups['hostname'], $ups['port'], $ups['timeout'] ?? null);

	if ($result['error'] !== '') {
		debug('apcupsd query failed: ' . $result['error']);

		// The poller runs in the background with its output discarded, so the Cacti log is
		// the only place an operator can see why an apcupsd UPS is down.
		cacti_log(sprintf('WARNING: apcupsd query for UPS %s (%s:%s) failed: %s', $ups['name'], $ups['hostname'], $ups['port'], $result['error']), false, 'APCUPSD');

		db_execute_prepared('UPDATE apcupsd_ups
			SET status = 1, error_message = ?
			WHERE id = ?',
			[substr($result['error'], 0, 255), $ups['id']]);

		return;
	}

	$ups_status = 1;
	$sql_insert = 'REPLACE INTO apcupsd_ups_stats (ups_id';
	$sql_data   = 'VALUES (?';
	$sql_params = [$ups['id']];

	foreach ($result['vars'] as $keyword => $value) {
		debug('Output:' . $keyword . ' : ' . $value);

		if (!array_key_exists($keyword, $ups_database)) {
			debug('WARNING: Column ' . $keyword . ' is unknown with value ' . $value);

			continue;
		}

		if ($keyword == 'STATUS') {
			$ups_status = ($value == 'ONLINE' || $value == 'ONLINE SLAVE') ? 3 : 1;
		}

		$sql_params[] = $value;
		$sql_insert  .= ', `' . $ups_database[$keyword]['db_column'] . '`';
		$sql_data    .= ', ?';
	}

	db_execute_prepared("$sql_insert) $sql_data)", $sql_params);

	db_execute_prepared('UPDATE apcupsd_ups
		SET status = ?, error_message = "", last_updated = NOW()
		WHERE id = ?',
		[$ups_status, $ups['id']]);
}
/**
 * Brings a UPS's linked Cacti device onto the availability check this plugin
 * now relies on. apcupsd and NUT devices were originally created with
 * availability checking turned off ("None"), which left Cacti's poller forcing
 * their status back to Up every cycle and fighting the status this poller used
 * to write - so the device flapped Up/Down and spammed thold/monitor alerts.
 *
 * Devices still on that old "None" setting are switched to a TCP ping of their
 * service host/port so Cacti owns their up/down status on its own. SNMP devices
 * (which already use an SNMP availability check) and any device an operator has
 * since given an availability method are left untouched. The change is written
 * through api_device_save() - the same authoritative path device creation uses
 * - so it lands in the main database and is propagated to the assigned poller,
 * rather than touching only a local poller row that a later full sync would
 * revert (making this run again every poll).
 *
 * @param array $ups The apcupsd_ups row, including its linked host_id.
 *
 * @return void
 */
function apcupsd_upgrade_host_availability($ups): void {
	if ($ups['host_id'] <= 0 || $ups['type_id'] == 2) {
		return;
	}

	$host = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$ups['host_id']]);

	// 0 is AVAIL_NONE: only upgrade devices still on the old "no availability
	// check" default so an operator's own choice is never overwritten.
	if (!cacti_sizeof($host) || (int) $host['availability_method'] != 0) {
		return;
	}

	$avail = apcupsd_device_availability_fields($ups['hostname'], $ups['port'], $ups['timeout']);

	// Preserve every other device field; only the availability check changes.
	api_device_save($host['id'], $host['host_template_id'], $host['description'], $avail['hostname'],
		$host['snmp_community'], $host['snmp_version'], $host['snmp_username'], $host['snmp_password'],
		$host['snmp_port'], $host['snmp_timeout'], $host['disabled'], $avail['availability_method'],
		$avail['ping_method'], $avail['ping_port'], $avail['ping_timeout'], $host['ping_retries'], $host['notes'],
		$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'], $host['snmp_context'], $host['snmp_engine_id'],
		$host['max_oids'], $host['device_threads'], $host['poller_id'], $host['site_id'], $host['external_id'], $host['location'], $host['bulk_walk_size']);

	cacti_log(sprintf('NOTE: Enabled TCP availability checking on Device[%d] for UPS %s (%s:%s)', $host['id'], $ups['name'], $avail['hostname'], $ups['port']), false, 'APCUPSD');
}

/**
 * Polls a single NUT-based UPS by asking its upsd server for every variable
 * over the native NUT protocol (see includes/nut.php), translating them into
 * apcupsd_ups_stats columns. The linked device's up/down status is left to
 * Cacti's own availability check. Called from this script's main flow
 * for each enabled NUT-type UPS.
 *
 * @param array $ups The apcupsd_ups row for the UPS being polled.
 *
 * @return bool True when the NUT server responded and a reading was
 *              recorded; false when the query failed, in which case the
 *              error is stored in the UPS's error_message.
 */
function collect_nut_ups_data($ups): bool {
	$result = apcupsd_nut_query(
		$ups['hostname'],
		$ups['port'],
		$ups['nut_ups_name'],
		$ups['nut_username'],
		$ups['nut_password'],
		$ups['nut_tls'] == 'on',
		apcupsd_normalize_timeout($ups['timeout'] ?? null),
		(string) ($ups['nut_cafile'] ?? ''),
		($ups['nut_tls_selfsigned'] ?? '') == 'on'
	);

	if ($result['error'] === '' && !cacti_sizeof($result['vars'])) {
		$result['error'] = __('The NUT server did not return any variables for this UPS.', 'apcupsd');
	}

	if ($result['error'] !== '') {
		debug('NUT query failed: ' . $result['error']);

		// The poller runs in the background with its output discarded, so the Cacti log is
		// the only place an operator can see why a NUT UPS is down.
		cacti_log(sprintf('WARNING: NUT query for UPS %s (%s:%s) failed: %s', $ups['name'], $ups['hostname'], $ups['port'], $result['error']), false, 'APCUPSD');

		db_execute_prepared('UPDATE apcupsd_ups
			SET status = 1, error_message = ?
			WHERE id = ?',
			[substr($result['error'], 0, 255), $ups['id']]);

		return false;
	}

	$stats  = apcupsd_nut_build_stats($result['vars'], $ups, $result['version']);
	$online = apcupsd_nut_status_online($stats['ups_status']);

	// The column names come from apcupsd_nut_build_stats(), never from the server.
	db_execute_prepared('REPLACE INTO apcupsd_ups_stats (`' . implode('`, `', array_keys($stats)) . '`)
		VALUES (' . implode(', ', array_fill(0, count($stats), '?')) . ')',
		array_values($stats));

	db_execute_prepared('UPDATE apcupsd_ups
		SET status = ?, error_message = "", last_updated = NOW()
		WHERE id = ?',
		[$online ? 3 : 1, $ups['id']]);

	return true;
}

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
