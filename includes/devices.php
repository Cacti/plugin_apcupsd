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
 *
 * @return void
 */
function apcupsd_add_device(array $ups, int $host_template_id): void {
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
	}

	if ($host_id > 0 && db_execute_prepared('UPDATE apcupsd_ups SET host_id = ?
		WHERE id = ? AND host_id = ? AND config_revision = ?',
		[$host_id, $ups['id'], $ups['host_id'], $ups['config_revision']]) && db_affected_rows() === 1) {
		if (apcupsd_mirror_link($ups, (int) $host_id)) {
			automation_update_device($host_id);
		}
	} else {
		cacti_log('WARNING: Unable to link a device for UPS ' . $ups['id'], false, 'APCUPSD');
	}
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
 * Copy settings only. A second graph owner cannot inherit the original host.
 *
 * @param array $ups Source definition.
 * @param string $name Name pattern.
 *
 * @return array Disabled, unlinked definition for sql_save().
 */
function apcupsd_duplicate_definition(array $ups, string $name): array {
	$copy = array_diff_key($ups, array_flip(['status', 'error_message', 'last_updated', 'last_attempt', 'snmp_skipped', 'snmp_checked']));
	$copy['id'] = 0;
	$copy['name'] = str_replace('<ups>', $ups['name'], $name);
	$copy['host_id'] = 0;
	$copy['enabled'] = '';
	$copy['config_revision'] = bin2hex(random_bytes(16));

	return $copy;
}

/**
 * A device identifies exactly one UPS in the script server.
 *
 * @param int $host Device requested by the operator.
 * @param int $id UPS being saved, zero for a new one.
 *
 * @return bool True if the requested link has no other owner.
 */
function apcupsd_host_available(int $host, int $id): bool {
	return $host === 0 || (string) db_fetch_cell_prepared(
		'SELECT COUNT(*) FROM apcupsd_ups WHERE host_id = ? AND id <> ?', [$host, $id]
	) === '0';
}

/**
 * Serialize the ownership check and save with device provisioning.
 *
 * @param array $save Validated UPS fields.
 *
 * @return int|false Saved ID, or false for an unavailable link or failed write.
 */
function apcupsd_save_definition(array $save) {
	if (!apcupsd_link_lock()) {
		return false;
	}

	try {
		if ($save['host_id'] > 0) {
			$host_poller = db_fetch_cell_prepared('SELECT poller_id FROM host WHERE id = ?', [$save['host_id']]);
			$poller = $save['poller_id'] ?? db_fetch_cell_prepared('SELECT poller_id FROM apcupsd_ups WHERE id = ?', [$save['id']]);

			if (!$host_poller || (int) $host_poller !== (int) ($poller ?: 1)) {
				raise_message('apcupsd_collector', __('Select a Cacti Device on the same data collector as the UPS.', 'apcupsd'), MESSAGE_LEVEL_ERROR);

				return false;
			}
		}

		if (!apcupsd_host_available((int) $save['host_id'], (int) $save['id'])) {
			raise_message('apcupsd_link', __('A Cacti Device can only be linked to one UPS.', 'apcupsd'), MESSAGE_LEVEL_ERROR);

			return false;
		}

		$save['config_revision'] = bin2hex(random_bytes(16));
		$save['status'] = 0;
		$save['last_attempt'] = 0;
		$save['snmp_skipped'] = '';
		$save['snmp_checked'] = 0;
		$save['error_message'] = '';

		return sql_save($save, 'apcupsd_ups');
	} finally {
		apcupsd_link_unlock();
	}
}

/**
 * Limit link changes to a single writer on the main server.
 *
 * @return bool True while this connection owns the lock.
 */
function apcupsd_link_lock(): bool {
	return apcupsd_task_lock('links', 0, 5, APCUPSD_GRAPH_LOCK_TIMEOUT)
		?? (int) db_fetch_cell_prepared('SELECT GET_LOCK(?, 5)', ['cacti.apcupsd.links']) === 1;
}

/**
 * Release the main server link lock.
 *
 * @return void
 */
function apcupsd_link_unlock(): void {
	if (isset($GLOBALS['apcupsd_task_lock_ids']['links'][0])) {
		apcupsd_task_unlock('links', 0);
	} else {
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', ['cacti.apcupsd.links']);
	}
}

/**
 * Recheck ownership on main after polling. Never change a shared device.
 *
 * @param array $ups Configuration used by the collector.
 *
 * @return void
 */
function apcupsd_provision(array $ups): void {
	if (!apcupsd_link_lock()) {
		return;
	}

	try {
		$row = db_fetch_row_prepared("SELECT * FROM apcupsd_ups WHERE id = ? AND poller_id = ?
			AND config_revision = ? AND enabled = 'on'", [$ups['id'], $ups['poller_id'], $ups['config_revision']]);

		if (!$row || !apcupsd_host_available((int) $row['host_id'], (int) $row['id'])) {
			return;
		}

		if ($row['host_id'] > 0) {
			$exists = db_fetch_cell_prepared('SELECT COUNT(*) FROM host WHERE id = ?', [$row['host_id']]);

			if ((string) $exists !== '0') {
				apcupsd_mirror_link($row, (int) $row['host_id']);
				apcupsd_upgrade_host_availability($row);

				return;
			}
		}

		$template = (int) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash = ?', [APCUPSD_HOST_TEMPLATE_HASH]);

		if ($template > 0) {
			apcupsd_add_device($row, $template);
		}
	} finally {
		apcupsd_link_unlock();
	}
}

/**
 * Validate the entire UDP port before database coercion.
 *
 * @param string $port Form value.
 *
 * @return bool Whether this is a usable port.
 */
function apcupsd_valid_snmp_port(string $port): bool {
	return ctype_digit($port) && (int) $port >= 1 && (int) $port <= 65535;
}

/**
 * Script validation starts a local CLI process even while this connection
 * points to main. Make its host lookup work before running automation.
 *
 * @param array $ups Authoritative UPS row.
 * @param int $host_id Device assigned on main.
 *
 * @return bool Whether the local reader can resolve the link.
 */
function apcupsd_mirror_link(array $ups, int $host_id): bool {
	global $config, $local_db_cnn_id;

	if ($config['poller_id'] <= 1) {
		return true;
	}

	$params = [$host_id, $ups['id'], $ups['poller_id'], $ups['config_revision']];

	return $local_db_cnn_id instanceof PDO && db_execute_prepared(
		'UPDATE apcupsd_ups SET host_id = ? WHERE id = ? AND poller_id = ? AND config_revision = ?',
		$params, false, $local_db_cnn_id
	) && db_fetch_cell_prepared('SELECT id FROM apcupsd_ups WHERE host_id = ? AND id = ? AND poller_id = ? AND config_revision = ?',
		$params, '', false, $local_db_cnn_id) == $ups['id'];
}
