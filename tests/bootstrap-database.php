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

require_once dirname(__DIR__, 3) . '/lib/database.php';
require_once __DIR__ . '/bootstrap-unit.php';
require_once dirname(__DIR__) . '/includes/database.php';
require_once dirname(__DIR__) . '/includes/dashboard.php';
require_once dirname(__DIR__) . '/setup.php';

/**
 * Create a private session. Every write targets a temporary table shadowing
 * the real one. A failed CREATE aborts setup before any DML runs.
 *
 * @return PDO Connection owning this test's tables.
 */
function apcupsd_test_session(): PDO {
	$host = getenv('CACTI_E2E_DB_HOST');
	$name = getenv('CACTI_E2E_DB_NAME');
	$port = getenv('CACTI_E2E_DB_PORT') ?: 3306;

	if (!$host || !$name) {
		throw new RuntimeException('Set CACTI_E2E_DB_* for a disposable database.');
	}

	$db = new PDO("mysql:host=$host;port=$port;dbname=$name", getenv('CACTI_E2E_DB_USER'), getenv('CACTI_E2E_DB_PASS'));
	$db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");

	// LIKE copies the installed schema without rows. MariaDB requires
	// different source and target names until the temporary table exists.
	$db->exec('CREATE TEMPORARY TABLE fixture_ups LIKE apcupsd_ups');
	$db->exec('ALTER TABLE fixture_ups RENAME TO apcupsd_ups');
	$db->exec('CREATE TEMPORARY TABLE fixture_stats LIKE apcupsd_ups_stats');
	$db->exec('ALTER TABLE fixture_stats RENAME TO apcupsd_ups_stats');
	$db->exec('CREATE TEMPORARY TABLE host (id INT PRIMARY KEY, poller_id INT DEFAULT 1, description VARCHAR(80), status INT, disabled CHAR(2), availability_method INT)');

	$db->exec('CREATE TEMPORARY TABLE host_template (id INT PRIMARY KEY, hash CHAR(32))');

	return $db;
}

/** Record transport requests and answer from the current case. */
function cacti_snmp_get($hostname, $community, $oid, ...$options) {
	$GLOBALS['requests'][] = [$oid, $options[7]];

	return $GLOBALS['answers'][$oid] ?? 'U';
}

/** Return the current test's NIS reply. */
function apcupsd_nis_query(...$args): array {
	return $GLOBALS['reply'];
}

/** Return the current test's NUT reply. */
function apcupsd_nut_query(...$args): array {
	return $GLOBALS['reply'];
}

/** The fixture SQL uses ordinary whitespace only. */
function clean_up_lines($value): string {
	return (string) $value;
}

/** Identify each independent Cacti connection. */
function cacti_object_hash($object): string {
	return sprintf('%016x0000000000000000', spl_object_id($object));
}

/** Count prepared statement parameters as in Cacti. */
function cacti_count($value): int {
	return is_countable($value) ? count($value) : 0;
}
define('POLLER_VERBOSITY_DEVDBG', 6);

/** Record Cacti device API inputs and give the new host a stable ID. */
function api_device_save(...$args): int {
	$GLOBALS['device_calls'][] = $args;

	return $args[0] ?: ($GLOBALS['new_host_id'] ?? 77);
}

/** Record automation separately from device creation. */
function automation_update_device($id): void {
	$GLOBALS['automation'][] = $id;
}
