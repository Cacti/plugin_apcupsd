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
require_once __DIR__ . '/../support/admin.php';

beforeEach(function () {
	apcupsd_test_reset_db_mocks();
	$GLOBALS['__test_messages'] = $GLOBALS['__test_saved'] = [];
	$GLOBALS['__test_request'] = [];
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'GET_LOCK', '1');
});

afterEach(function () {
	unset($GLOBALS['__test_error'], $GLOBALS['__test_save_result'], $GLOBALS['__test_messages'], $GLOBALS['__test_saved']);
	$GLOBALS['__test_request'] = [];
	apcupsd_test_reset_db_mocks();
});

/**
 * Load the real dispatcher once with a private, empty core include tree.
 * Cacti authentication and HTML chrome are outside this controller fixture.
 *
 * @return void
 */
function apcupsd_test_admin(): void {
	global $config, $fields_snmp_item;

	if (function_exists('form_save')) {
		return;
	}

	$cwd = getcwd();
	$old = $config['base_path'];
	$root = apcupsd_test_directory();
	mkdir($root . '/plugins/apcupsd', 0700, true);
	mkdir($root . '/include');
	mkdir($root . '/lib');
	touch($root . '/include/auth.php');

	foreach (['api_automation', 'api_graph', 'api_data_source', 'api_device', 'api_tree', 'data_query', 'poller', 'template', 'utility', 'rrd'] as $file) {
		touch($root . '/lib/' . $file . '.php');
	}

	$fields_snmp_item = [];
	$config['base_path'] = $root;
	chdir($root . '/plugins/apcupsd');
	test_set_request(['action' => 'save']);

	try {
		require dirname(__DIR__, 2) . '/upses.php';
	} finally {
		$config['base_path'] = $old;
		chdir($cwd);
	}
}

it('validates SNMP ports before storing a new UPS', function (string $port, bool $accepted) {
	apcupsd_test_admin();
	test_set_request(['save_component_ups' => '1', 'type_id' => '2', 'host_id' => '0', 'snmp_port' => $port, 'name' => 'rack']);
	form_save();

	expect($GLOBALS['__test_messages'])->toContain($accepted ? 1 : 'apcupsd_port')
		->and($GLOBALS['__test_saved'][0]['snmp_port'] ?? null)->toBe($accepted ? $port : null);
})->with([
	'empty' => ['', false], 'negative' => ['-1', false], 'zero' => ['0', false], 'minimum' => ['1', true],
	'default' => ['161', true], 'legacy limit' => ['255', true], 'larger' => ['256', true],
	'alternate' => ['1161', true], 'maximum' => ['65535', true], 'overflow' => ['65536', false],
]);

it('stops on a failed save before changing any device', function () {
	apcupsd_test_admin();
	test_set_request(['save_component_ups' => '1', 'type_id' => '2', 'host_id' => '0', 'snmp_port' => '161']);
	$GLOBALS['__test_save_result'] = false;
	form_save();
	expect($GLOBALS['__test_messages'])->toBe([2]);
});

it('duplicates settings without a live device link', function () {
	apcupsd_test_admin();
	apcupsd_test_mock_db('db_fetch_row_prepared', 'FROM apcupsd_ups', ['id' => 1, 'name' => 'A', 'host_id' => 77, 'enabled' => 'on']);
	duplicate_ups([1], '<ups> copy');
	expect($GLOBALS['__test_saved'][0])->toMatchArray(['name' => 'A copy', 'host_id' => 0, 'enabled' => '']);
});

it('renders missing readings as unavailable even when the device was up', function () {
	apcupsd_test_admin();
	test_set_request(['rows' => 10]);
	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'SELECT ups.*, stats.*', [[
		'id' => 1, 'name' => 'UPS', 'enabled' => 'on', 'status' => 3, 'host_id' => 7, 'type_id' => 2,
		'ups_model' => null, 'ups_line_voltage' => null, 'ups_load_percent' => null, 'est_watts' => null,
		'hostname' => 'rack', 'snmp_port' => 1161, 'last_updated' => '2020-01-01'
	]]);

	ob_start();

	try {
		upses();
		expect(ob_get_contents())->toContain('Unavailable', 'state=0', 'rack:1161');
	} finally {
		ob_end_clean();
	}
});
