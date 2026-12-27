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

require_once __DIR__ . '/../../setup.php';
require_once __DIR__ . '/../../includes/dashboard.php';
require_once __DIR__ . '/../../includes/database.php';

beforeEach(function () {
	require_once __DIR__ . '/../../includes/collection.php';
	apcupsd_test_reset_db_mocks();
	$GLOBALS['__test_cacti_log'] = [];
	$GLOBALS['__test_db_calls'] = [];
	$GLOBALS['__test_db_update_table_result'] = true;
});

afterEach(function () {
	apcupsd_test_reset_db_mocks();
});

it('refuses to write outside a transaction', function () {
	apcupsd_test_mock_db('db_execute_prepared', 'START TRANSACTION', false);
	expect(apcupsd_publish([], []))->toBeFalse()
		->and(apcupsd_sync_definitions([], $this->createStub(PDO::class)))->toBeFalse()
		->and(array_column($GLOBALS['__test_db_calls'], 'sql'))->toBe(['START TRANSACTION', 'START TRANSACTION']);
});

it('returns an interrupted cycle on a failed configuration read', function () {
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'GET_LOCK', '1');
	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM apcupsd_ups', false);
	expect(apcupsd_poll_cycle(1))->toMatchArray(['attempted' => 0, 'skipped' => 1]);
});

it('does not edit a link while another writer owns it', function () {
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'GET_LOCK', '0');
	apcupsd_provision([]);
	expect(apcupsd_save_definition([]))->toBeFalse()->and($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('does not replace a definition after a failed remote read or write', function (string $call, string $query) {
	apcupsd_test_mock_db($call, $query, false);
	$context = ['remote_poller_id' => 2, 'rcnn_id' => $this->createStub(PDO::class)];
	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM apcupsd_ups', [['id' => 3, 'poller_id' => 2, 'config_revision' => 'test']]);

	expect(apcupsd_replicate_out($context))->toBe($context)
		->and(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain('ROLLBACK')
		->and(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('Cannot synchronize');
})->with([
	'read' => ['db_fetch_row_prepared', 'FOR UPDATE'],
	'reset' => ['db_execute_prepared', 'DELETE FROM apcupsd_ups_stats'],
	'write' => ['db_execute_prepared', 'INSERT INTO apcupsd_ups'],
]);

it('resolves a legacy alias but never looks up unlinked devices', function () {
	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM data_local', [['local_data_id' => 99, 'data_source_name' => 'ups_legacy_volts']]);
	expect(apcupsd_dashboard_find_data_source(0, ['volts']))->toBe([0, ''])
		->and(apcupsd_dashboard_find_data_source(87654, ['volts']))->toBe([99, 'ups_legacy_volts']);
});

it('uses the correct primary key shape for fresh and existing remote tables', function (bool $exists) {
	$GLOBALS['__test_table_exists'] = ['apcupsd_ups' => $exists, 'apcupsd_ups_stats' => $exists];
	$remote = $this->createStub(PDO::class);

	try {
		apcupsd_replicate_out(['remote_poller_id' => 2, 'rcnn_id' => $remote]);
		$calls = array_slice($GLOBALS['__test_db_calls'], 0, 2);
		expect(array_column($calls, 'fn'))->toBe(array_fill(0, 2, $exists ? 'db_update_table' : 'db_table_create'))
			->and(array_column(array_column($calls, 'data'), 'primary'))->toBe($exists ? [['id'], ['ups_id']] : ['id', 'ups_id']);
	} finally {
		unset($GLOBALS['__test_table_exists']);
	}
})->with(['fresh' => false, 'existing' => true]);
