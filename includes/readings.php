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

/**
 * Live joins keep the UPS visible while excluding its old measurements.
 * Tolerate one missed poll. The status code also represents battery power.
 *
 * @return string SQL predicate for the ups alias.
 */
function apcupsd_live_sql(): string {
	$seconds = 2 * ((int) read_config_option('poller_interval') ?: 300);

	return "ups.enabled = 'on' AND ups.status <> 0 AND COALESCE(ups.error_message, '') = ''
		AND ups.last_updated BETWEEN DATE_SUB(NOW(), INTERVAL $seconds SECOND) AND NOW()";
}

/**
 * Record a completed attempt on one connection. Lock only after network I/O.
 * The timestamp is the collector's start time in microseconds, also used for
 * replay. A failure keeps the previous good sample and last_updated.
 *
 * @param array $ups Configuration snapshot at the start of the poll.
 * @param array $result Attempt, diagnostic and mapped readings.
 * @param mixed $db Target Cacti connection or false for the current one.
 * @param bool $replay Accept an already published or newer attempt during reconciliation.
 *
 * @return bool Whether the attempt committed or main already has the replay.
 */
function apcupsd_publish(array $ups, array $result, $db = false, bool $replay = false): bool {
	if (!db_execute_prepared('START TRANSACTION', [], false, $db)) {
		return false;
	}

	$committed = false;

	try {
		$owner = db_fetch_row_prepared("SELECT last_attempt FROM apcupsd_ups
			WHERE id = ? AND poller_id = ? AND enabled = 'on'
			AND config_revision = ? FOR UPDATE",
			[$ups['id'], $ups['poller_id'], $ups['config_revision']], false, $db);

		if (!$owner) {
			return false;
		}

		if ($owner['last_attempt'] >= $result['attempt']) {
			$committed = $replay && db_execute_prepared('COMMIT', [], false, $db);

			return $committed;
		}

		if ($result['error'] === '') {
			// Only mapped columns or columns from our own schema may reach SQL.
			$stats = $result['stats'];
			$stats['ups_id'] = $ups['id'];
			$sql = 'REPLACE INTO apcupsd_ups_stats (`' . implode('`, `', array_keys($stats)) . '`)
				VALUES (' . implode(', ', array_fill(0, cacti_sizeof($stats), '?')) . ')';

			if (!db_execute_prepared($sql, array_values($stats), false, $db)) {
				return false;
			}
		}

		$error = mb_strcut($result['error'], 0, 255);
		$saved = db_execute_prepared("UPDATE apcupsd_ups
			SET last_attempt = ?, status = ?, error_message = ?, snmp_skipped = ?, snmp_checked = ?,
			last_updated = IF(? = '', FROM_UNIXTIME(?), last_updated)
			WHERE id = ?", [
				$result['attempt'], $result['status'], $error, $result['skipped'], $result['checked'],
				$error, intdiv($result['attempt'], 1000000), $ups['id']
			], false, $db);

		$committed = $saved && db_execute_prepared('COMMIT', [], false, $db);

		return $committed;
	} finally {
		if (!$committed) {
			db_execute_prepared('ROLLBACK', [], false, $db);
			cacti_log('WARNING: UPS sample rejected or could not be saved for UPS ' . $ups['id'], false, 'APCUPSD');
		}
	}
}

/**
 * Reconcile the assigned collector without replacing its operational fields.
 * Replaying a snapshot never advances last_updated to the time of the sync.
 *
 * @param array $definitions Authoritative definitions for this collector.
 * @param PDO $remote Collector connection.
 *
 * @return bool Whether every remote change was committed.
 */
function apcupsd_sync_definitions(array $definitions, PDO $remote): bool {
	$columns = array_column(apcupsd_ups_table_data()['columns'], 'name');
	$fields = array_diff($columns, ['status', 'last_attempt', 'last_updated', 'error_message', 'snmp_skipped', 'snmp_checked']);
	$stats = array_flip(array_column(apcupsd_ups_stats_table_data()['columns'], 'name'));
	$ids = array_column($definitions, 'id');
	$keep = $ids ? ' WHERE id NOT IN (' . implode(',', array_fill(0, cacti_sizeof($ids), '?')) . ')' : '';
	$committed = false;

	if (!db_execute_prepared('START TRANSACTION', [], false, $remote)) {
		return false;
	}

	try {
		foreach ($definitions as $ups) {
			$local = db_fetch_row_prepared('SELECT ups.*, stats.* FROM apcupsd_ups AS ups
				LEFT JOIN apcupsd_ups_stats AS stats ON stats.ups_id = ups.id
				WHERE ups.id = ? FOR UPDATE', [$ups['id']], false, $remote);

			if ($local === false) {
				return false;
			}

			$same = $local && $ups['config_revision'] !== '' && $local['poller_id'] == $ups['poller_id'] && $local['config_revision'] === $ups['config_revision'];

			if ($same && $local['last_attempt'] > $ups['last_attempt'] && $ups['enabled'] === 'on') {
				$result = [
					'attempt' => (int) $local['last_attempt'], 'error' => (string) $local['error_message'],
					'status' => $local['status'], 'stats' => array_intersect_key($local, $stats),
					'skipped' => $local['snmp_skipped'], 'checked' => $local['snmp_checked']
				];

				if (($result['error'] === '' && !$local['ups_id']) || !apcupsd_publish($ups, $result, false, true)) {
					return false;
				}
			}

			// Provisioning can update host_id without changing the configuration
			// revision. Refresh it while the collector row is locked.
			if ($same && $local['host_id'] != $ups['host_id']) {
				$host = db_fetch_cell_prepared('SELECT host_id FROM apcupsd_ups
					WHERE id = ? AND poller_id = ? AND config_revision = ?',
					[$ups['id'], $ups['poller_id'], $ups['config_revision']]);

				if (!is_numeric($host)) {
					return false;
				}

				$ups['host_id'] = (int) $host;
			}

			$values = array_intersect_key($ups, array_flip($fields));

			if (!$same) {
				$values += ['status' => 0, 'last_attempt' => 0, 'error_message' => '', 'snmp_skipped' => '', 'snmp_checked' => 0];

				if (!db_execute_prepared('DELETE FROM apcupsd_ups_stats WHERE ups_id = ?', [$ups['id']], false, $remote)) {
					return false;
				}
			}

			$assignments = implode(', ', array_map(fn ($name) => "`$name` = ?", array_keys($values)));
			$sql = $local ? "UPDATE apcupsd_ups SET $assignments WHERE id = ?" : "INSERT INTO apcupsd_ups SET $assignments";
			$params = array_values($values);

			if ($local) {
				$params[] = $ups['id'];
			}

			if (!db_execute_prepared($sql, $params, false, $remote)) {
				return false;
			}
		}

		$committed = db_execute_prepared("DELETE FROM apcupsd_ups$keep", $ids, false, $remote)
			&& db_execute_prepared('DELETE FROM apcupsd_ups_stats WHERE ups_id NOT IN (SELECT id FROM apcupsd_ups)', [], false, $remote)
			&& db_execute_prepared('COMMIT', [], false, $remote);

		return $committed;
	} finally {
		if (!$committed) {
			db_execute_prepared('ROLLBACK', [], false, $remote);
		}
	}
}
