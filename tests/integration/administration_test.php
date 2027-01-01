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
	test_set_request(['save_component_ups' => '1', 'name' => 'rack', 'type_id' => '2', 'host_id' => '0', 'snmp_port' => '161']);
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

/**
 * Save the edit form of a stored UPS with its secret fields left blank.
 *
 * @param array<string, mixed> $stored  Stored columns to override.
 * @param array<string, mixed> $request Submitted fields to override.
 *
 * @return array<string, mixed>|null The saved row, or null when nothing was saved.
 */
function apcupsd_test_edit(array $stored, array $request): ?array {
	apcupsd_test_admin();

	$stored += [
		'id'           => 9, 'host_id' => 0, 'type_id' => 3, 'hostname' => 'nut1.example', 'port' => 3493, 'timeout' => 5,
		'nut_username' => 'monitor', 'nut_password' => 'nutpw', 'nut_tls' => 'on', 'snmp_version' => 3,
		'snmp_port'    => 161, 'snmp_password' => 'authpw', 'snmp_priv_passphrase' => 'privpw',
	];

	apcupsd_test_mock_db('db_fetch_row_prepared', 'FROM apcupsd_ups', $stored);
	test_set_request($request + [
		'save_component_ups' => '1', 'id' => '9', 'host_id' => '0', 'name' => 'rack', 'timeout' => '5',
		'type_id'            => (string) $stored['type_id'], 'hostname' => $stored['hostname'], 'snmp_hostname' => $stored['hostname'],
		'port'               => (string) $stored['port'], 'nut_ups_name' => 'ups', 'nut_username' => $stored['nut_username'],
		'nut_password'       => '', 'snmp_version' => (string) $stored['snmp_version'], 'snmp_port' => (string) $stored['snmp_port'],
		'snmp_auth_protocol' => 'SHA', 'snmp_password' => '', 'snmp_priv_protocol' => 'AES', 'snmp_priv_passphrase' => '',
	] + ($stored['nut_tls'] === 'on' ? ['nut_tls' => 'on'] : []));

	form_save();

	return $GLOBALS['__test_saved'][0] ?? null;
}

it('keeps the stored secrets when other fields of a UPS are edited', function (int $type) {
	$saved = apcupsd_test_edit(['type_id' => $type], ['name' => 'renamed', 'description' => 'rack 4', 'timeout' => '9', 'nut_ups_name' => 'ups2']);

	expect($saved)->toMatchArray(['name' => 'renamed', 'snmp_password' => 'authpw', 'snmp_priv_passphrase' => 'privpw'])
		->and($saved['nut_password'] ?? null)->toBe($type === 3 ? 'nutpw' : null)
		->and($GLOBALS['__test_messages'])->toBe([1]);
})->with(['SNMP' => [2], 'NUT' => [3]]);

it('asks for the secret again when the connection of a UPS changes', function (array $stored, array $request) {
	expect(apcupsd_test_edit($stored, $request))->toBeNull()
		->and($GLOBALS['__test_messages'])->toBe(['apcupsd_secret_required']);
})->with([
	'NUT hostname'              => [[], ['hostname' => 'nut2.example']],
	'NUT port'                  => [[], ['port' => '3494']],
	'NUT TLS'                   => [['nut_tls' => ''], ['nut_tls' => 'on']],
	'SNMP hostname'             => [['type_id' => 2], ['snmp_hostname' => 'ups2.example']],
	'SNMP port'                 => [['type_id' => 2], ['snmp_port' => '1161']],
	'SNMP version'              => [['type_id' => 2, 'snmp_version' => 2], ['snmp_version' => '3']],
	'SNMP auth only'            => [['type_id' => 2], ['snmp_hostname' => 'ups2.example', 'snmp_priv_protocol' => '[None]']],
	'SNMP one of two'           => [['type_id' => 2], ['snmp_hostname' => 'ups2.example', 'snmp_password' => 'newauthpw']],
	'apcupsd to NUT'            => [['type_id' => 1], ['type_id' => '3']],
	'NUT to SNMP'               => [[], ['type_id' => '2']],
	'unlinked in the same save' => [['host_id' => 7], ['host_id' => '0', 'hostname' => 'nut2.example']],
]);

it('saves a changed connection with the secrets entered again', function () {
	expect(apcupsd_test_edit([], ['hostname' => 'nut2.example', 'nut_password' => 'newpw']))
		->toMatchArray(['hostname' => 'nut2.example', 'nut_password' => 'newpw']);
	$GLOBALS['__test_saved'] = [];
	expect(apcupsd_test_edit(['type_id' => 2], ['snmp_hostname' => 'ups2.example', 'snmp_password' => 'newauthpw', 'snmp_priv_passphrase' => 'newprivpw']))
		->toMatchArray(['hostname' => 'ups2.example', 'snmp_password' => 'newauthpw', 'snmp_priv_passphrase' => 'newprivpw']);
});

it('drops an unused secret instead of asking for it when the connection changes', function (array $stored, array $request, array $expected) {
	expect(apcupsd_test_edit($stored, $request))->toMatchArray($expected);
})->with([
	'SNMP v2c'      => [['type_id' => 2, 'snmp_version' => 2], ['snmp_hostname' => 'ups2.example'], ['snmp_password' => '', 'snmp_priv_passphrase' => '']],
	'no privacy'    => [['type_id' => 2], ['snmp_hostname' => 'ups2.example', 'snmp_password' => 'newauthpw', 'snmp_priv_protocol' => '[None]'], ['snmp_password' => 'newauthpw', 'snmp_priv_passphrase' => '']],
	'apcupsd'       => [['type_id' => 1], ['hostname' => 'apc2.example'], ['snmp_password' => '', 'snmp_priv_passphrase' => '']],
	'anonymous NUT' => [[], ['hostname' => 'nut2.example', 'nut_username' => ''], ['nut_password' => '']],
	'NUT to apcupsd' => [[], ['type_id' => '1', 'hostname' => 'apc2.example'], ['nut_password' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => '']],
	'NUT to SNMP'    => [['snmp_version' => 2], ['type_id' => '2', 'snmp_hostname' => 'ups2.example'], ['nut_password' => '', 'snmp_password' => '']],
]);

it('keeps no stored secret for a type it does not know', function () {
	$stored = ['type_id' => 3, 'hostname' => 'nut1.example', 'port' => 3493, 'nut_password' => 'nutpw'];

	expect(apcupsd_keep_stored_secrets(['type_id' => '2.9', 'hostname' => 'nut2.example', 'port' => 3493], $stored)['nut_password'] ?? null)->toBe('');
});

it('accepts only the known UPS types', function (string $type) {
	expect(apcupsd_test_edit([], ['type_id' => $type, 'hostname' => 'nut2.example']))->toBeNull();
})->with(['2.9', '3.0', '4', '03', ' 3', 'x']);

it('draws the edit form without the saved secrets and says when to enter them again', function () {
	global $fields_ups_edit;

	apcupsd_test_admin();
	$secrets         = ['nut_password' => 'nutpw', 'snmp_password' => 'authpw', 'snmp_priv_passphrase' => 'privpw'];
	$previous        = $fields_ups_edit;
	$fields_ups_edit = array_fill_keys(array_keys($secrets), ['description' => 'Help.', 'default' => 'global']) + ['location' => []];

	apcupsd_test_mock_db('db_fetch_row_prepared', 'FROM apcupsd_ups', ['id' => 9, 'name' => 'rack', 'host_id' => 0] + $secrets);
	test_set_request(['id' => '9']);

	ob_start();

	try {
		ups_edit();
	} finally {
		$html            = ob_get_clean();
		$form            = $GLOBALS['__test_form'] ?? [];
		$fields_ups_edit = $previous;
		unset($GLOBALS['__test_form']);
	}

	expect($form['values']['name'])->toBe('rack');

	foreach ($secrets as $field => $value) {
		expect($form['values'][$field])->toBe('')
			->and($form['fields'][$field]['default'])->toBe('')
			->and($form['fields'][$field]['description'])->toContain('Help. Leave blank to keep the saved value.')->toContain('Enter it again when you change')
			->and($html)->not->toContain($value);
	}
});

it('returns no linked devices when their lookup fails', function () {
	apcupsd_test_admin();
	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'INNER JOIN apcupsd_ups', [['id' => '7'], ['id' => '8']]);
	expect(apcupsd_linked_host_ids([1, 2]))->toBe(['7', '8']);

	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'INNER JOIN apcupsd_ups', false);
	expect(apcupsd_linked_host_ids([1, 2]))->toBe([]);
});

it('limits the UPS text boxes to what their columns hold', function (string $start, string $column) {
	require_once __DIR__ . '/../../includes/database.php';

	$types = array_column(apcupsd_ups_table_data()['columns'], 'type', 'name');
	$page  = (string) file_get_contents(__DIR__ . '/../../upses.php');

	expect(preg_match('/^varchar\((\d+)\)$/', $types[$column], $size))->toBe(1);
	expect(preg_match('/^' . $start . ".*?'max_length'\s*=> '(\d+)'/ms", $page, $limit))->toBe(1);
	expect($limit[1])->toBe($size[1]);
})->with([
	'name'      => ["\t'name' => \[", 'name'],
	'hostnames' => ['\$hostname_box = \[', 'hostname'],
]);

it('gives both hostname boxes the shared limit', function () {
	$page = (string) file_get_contents(__DIR__ . '/../../upses.php');

	expect(preg_match_all("/^\t'(?:snmp_)?hostname' => \[(?:(?!max_length)[^\]])*\] \+ \\\$hostname_box,$/m", $page))->toBe(2);
});

it('encodes the search text and location in the list link', function () {
	$page = (string) file_get_contents(__DIR__ . '/../../upses.php');

	expect($page)->toContain("'&filter='+encodeURIComponent($('#filter').val())")
		->toContain("'&location='+encodeURIComponent($('#location').val())");
});
