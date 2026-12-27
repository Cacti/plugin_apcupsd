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

require_once __DIR__ . '/nut.php';
require_once __DIR__ . '/nis.php';
require_once __DIR__ . '/readings.php';

require_once __DIR__ . '/devices.php';

/**
 * Read a mapped OID with the UPS's own credentials, port and timeout.
 *
 * @param array $ups UPS configuration.
 * @param string $oid Numeric OID.
 *
 * @return mixed Cacti's value or failure marker.
 */
function apcupsd_snmp_read(array $ups, string $oid) {
	return cacti_snmp_get($ups['hostname'], $ups['snmp_community'], $oid, $ups['snmp_version'],
		$ups['snmp_username'], $ups['snmp_password'], $ups['snmp_auth_protocol'], $ups['snmp_priv_passphrase'],
		$ups['snmp_priv_protocol'], $ups['snmp_context'], $ups['snmp_port'], $ups['snmp_timeout'], 1, 'SNMP',
		$ups['snmp_engine_id']);
}

/**
 * Probe uptime before optional fields. U is ambiguous (timeouts included).
 * Retry one miss immediately on the next poll. After two misses, skip the
 * field for at most three cycles, including the detection window.
 *
 * @param array $ups UPS configuration.
 * @param array $result Empty poll outcome with its original attempt time.
 *
 * @return array Poll outcome with mapped SNMP fields.
 */
function apcupsd_snmp_result(array $ups, array $result): array {
	global $ups_database;

	$ticks = apcupsd_snmp_read($ups, '.1.3.6.1.2.1.1.3.0');

	if (!is_numeric($ticks) || $ticks < 0) {
		$result['error'] = __('SNMP uptime unavailable', 'apcupsd');

		return $result;
	}

	$checked = (int) $ups['snmp_checked'];
	$skipped = [];
	$previous = [];
	$ttl = 3 * ((int) read_config_option('poller_interval') ?: 300);

	if ($ups['error_message'] === '' && $checked > time() - $ttl && $ups['snmp_skipped'] !== '') {
		$previous = explode(',', $ups['snmp_skipped']);
	} else {
		$checked = time();
	}

	$stats = [
		'ups_hostname' => $ups['hostname'], 'ups_version' => '1.0 (Cacti Plugin)',
		'ups_cable' => 'Ethernet Link', 'ups_driver' => 'Cacti', 'ups_mode' => 'Stand Alone'
	];
	$observed = false;

	foreach ($ups_database as $key => $field) {
		$oid = $field['snmp_ci'] ?? '';
		$column = $field['db_column'];

		if (in_array($oid, ['', 'NA', 'UNKNOWN'], true)) {
			continue;
		}

		if ($oid === 'CURDATE' || $column === 'ups_date') {
			$stats[$column] = date('Y-m-d H:i:s');

			continue;
		}

		if (in_array($key, $previous, true)) {
			$skipped[] = $key;

			continue;
		}

		$value = apcupsd_snmp_read($ups, $oid);

		if (!is_scalar($value) || $value === false || $value === 'U' || trim((string) $value) === '') {
			// Core normalizes both unsupported OIDs and timeouts to U or blank.
			$skipped[] = in_array('?' . $key, $previous, true) ? $key : '?' . $key;

			continue;
		}

		if (isset($field['snmp_enum'])) {
			if (!is_numeric($value)) {
				continue;
			}

			$value = $field['snmp_enum'][$value] ?? 'Unknown';
		} elseif ($key === 'LASTSTEST') {
			$date = DateTimeImmutable::createFromFormat('!m/d/Y', (string) $value);

			if (!$date) {
				continue;
			}

			$value = $date->format('Y-m-d H:i:s');
		} elseif (in_array($key, ['TIMELEFT', 'DLOWBATT'], true)) {
			if (!is_numeric($value)) {
				continue;
			}

			$value /= 6000;
		} elseif (in_array($key, ['NOMPOWER', 'NOMOUTV'], true)) {
			$value = explode(' ', (string) $value)[0];
		}

		$observed = true;
		$stats[$column] = $value;
	}

	if (!$observed) {
		$result['error'] = __('No UPS measurements returned by SNMP', 'apcupsd');

		return $result;
	}

	$result['checked'] = $checked;
	$result['skipped'] = implode(',', $skipped);
	$result['stats'] = $stats;
	$result['status'] = ($stats['ups_status'] ?? '') === 'ONBATT' ? 1 : 3;

	return $result;
}

/**
 * Complete all network I/O before publishing any change.
 *
 * @param array $ups Enabled UPS configuration.
 *
 * @return array{attempt:int,stats:array,status:int,error:string,skipped:string,checked:int}
 */
function apcupsd_collect(array $ups): array {
	global $ups_database;

	$result = [
		'attempt' => (int) (microtime(true) * 1000000),
		'stats' => [], 'status' => 1, 'error' => '', 'skipped' => '', 'checked' => 0
	];

	if ($ups['type_id'] == 2) {
		return apcupsd_snmp_result($ups, $result);
	}

	$nut = $ups['type_id'] == 3;
	$reply = $nut ? apcupsd_nut_query(
		$ups['hostname'], $ups['port'], $ups['nut_ups_name'], $ups['nut_username'], $ups['nut_password'],
		$ups['nut_tls'] == 'on',
		apcupsd_normalize_timeout($ups['timeout'] ?? null),
		(string) ($ups['nut_cafile'] ?? ''),
		($ups['nut_tls_selfsigned'] ?? '') == 'on',
		(string) ($ups['nut_tls_fingerprint'] ?? '')
	) : apcupsd_nis_query($ups['hostname'], $ups['port'], $ups['timeout'] ?? null);

	if ($reply['error'] !== '') {
		$result['error'] = $reply['error'];

		return $result;
	}

	$stats = [];

	if ($nut && cacti_sizeof($reply['vars'])) {
		$stats = apcupsd_nut_build_stats($reply['vars'], $ups, $reply['version']);
	} elseif (!$nut) {
		foreach ($reply['vars'] as $key => $value) {
			if (isset($ups_database[$key])) {
				$stats[$ups_database[$key]['db_column']] = $value;
			}
		}
	}

	if (!$stats) {
		$result['error'] = __('No UPS measurements returned', 'apcupsd');

		return $result;
	}

	$result['stats'] = $stats;
	$result['status'] = apcupsd_nut_status_online($stats['ups_status'] ?? '') ? 3 : 1;

	return $result;
}

/**
 * Keep a local snapshot even when main cannot be reached. Only main is
 * allowed to create or change devices.
 *
 * @param array $ups Selected UPS.
 * @param array $result Completed collector outcome.
 *
 * @return bool Whether a usable local sample was committed.
 */
function apcupsd_record_poll(array $ups, array $result): bool {
	global $config;

	if ($result['error'] !== '') {
		cacti_log(sprintf('WARNING: UPS %s (%s) query failed: %s', $ups['name'], $ups['hostname'], $result['error']), false, 'APCUPSD');
	}

	if (!apcupsd_publish($ups, $result)) {
		$result['error'] = __('Unable to store UPS measurements', 'apcupsd');
		$result['status'] = 1;
		$result['skipped'] = '';
		$result['checked'] = 0;

		if (!apcupsd_publish($ups, $result)) {
			return false;
		}
	}

	$success = $result['error'] === '';
	$remote = $config['poller_id'] > 1;

	if ($remote && (($config['connection'] ?? '') !== 'online' || !db_switch_remote_to_main())) {
		return $success;
	}

	try {
		if ((!$remote || apcupsd_publish($ups, $result)) && $success) {
			apcupsd_provision($ups);
		}
	} finally {
		if ($remote) {
			db_switch_main_to_local();
		}
	}

	return $success;
}

/**
 * Serialize a collector's cycles without holding row locks over network I/O.
 *
 * @param int $poller_id Local collector.
 *
 * @return array<int|string,int> Protocol counts and cycle counters.
 */
function apcupsd_poll_cycle(int $poller_id): array {
	$counts = [1 => 0, 2 => 0, 3 => 0, 'attempted' => 0, 'succeeded' => 0, 'failed' => 0, 'stale' => 0, 'oldest' => 0, 'skipped' => 0];
	$lock = 'cacti.apcupsd.collect.' . $poller_id;

	$registered = apcupsd_task_lock('collect', $poller_id, 0, APCUPSD_GRAPH_LOCK_TIMEOUT);

	if (!($registered ?? (int) db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', [$lock]) === 1)) {
		$counts['skipped'] = 1;

		return $counts;
	}

	try {
		$rows = db_fetch_assoc_prepared("SELECT * FROM apcupsd_ups
			WHERE enabled = 'on' AND poller_id = ? AND type_id IN (1, 2, 3) ORDER BY type_id, id", [$poller_id]);

		if (!is_array($rows)) {
			cacti_log('WARNING: Cannot load UPS definitions', false, 'APCUPSD');
			$counts['skipped'] = 1;

			return $counts;
		}

		foreach ($rows as $ups) {
			$counts[$ups['type_id']]++;
			$counts['attempted']++;
			$result = apcupsd_collect($ups);
			if ($registered && !apcupsd_task_renew('collect', $poller_id)) {
				$counts['failed']++;
				$counts['skipped'] = 1;

				break;
			}

			$ok = apcupsd_record_poll($ups, $result);
			$counts[$ok ? 'succeeded' : 'failed']++;
		}

		$ages = db_fetch_row_prepared("SELECT SUM(IF(" . apcupsd_live_sql() . ", 0, 1)) AS stale,
			MAX(TIMESTAMPDIFF(SECOND, last_updated, NOW())) AS oldest
			FROM apcupsd_ups AS ups WHERE poller_id = ? AND enabled = 'on'", [$poller_id]);

		$counts['stale'] = (int) ($ages['stale'] ?? 0);
		$counts['oldest'] = (int) ($ages['oldest'] ?? 0);

		return $counts;
	} finally {
		if ($registered) {
			apcupsd_task_unlock('collect', $poller_id);
		} else {
			db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
		}
	}
}
