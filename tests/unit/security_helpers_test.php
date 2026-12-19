<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../../includes/functions.php';

describe('apcupsd security helpers', function () {
	it('normalizes valid integers', function () {
		expect(apcupsd_normalize_positive_int('3551', 0))->toBe(3551);
	});

	it('falls back to the default on invalid data', function () {
		expect(apcupsd_normalize_positive_int('0 OR 1=1', 7))->toBe(7);
	});

	it('rejects mixed numeric payloads in the site filter', function () {
		expect(apcupsd_get_site_sql_where('9 OR 1=1'))->toBe('');
	});

	it('builds the site filter from a valid site id', function () {
		expect(apcupsd_get_site_sql_where('9'))->toBe('site_id = 9');
	});

	it('never returns a zero autocomplete rows limit', function () {
		expect(apcupsd_get_autocomplete_rows_limit('0'))->toBe(1);
	});
});

describe('apcupsd_host_template_imported', function () {
	beforeEach(function () {
		apcupsd_test_reset_db_mocks();
	});

	it('looks the host template up by the plugin template hash', function () {
		$captured = null;

		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM host_template', function ($sql, $params) use (&$captured) {
			$captured = $params;

			return '12';
		});

		expect(apcupsd_host_template_imported())->toBeTrue();
		expect($captured)->toBe([APCUPSD_HOST_TEMPLATE_HASH]);
	});

	it('reports a template that has not been imported', function () {
		expect(apcupsd_host_template_imported())->toBeFalse();
	});
});

describe('device rights for the UPS form and bulk actions', function () {
	afterEach(function () {
		unset($GLOBALS['__test_realms'], $GLOBALS['__test_allowed_devices']);
	});

	it('needs both the device editing realm and permission on the device', function () {
		$GLOBALS['__test_allowed_devices'] = [5];

		expect(apcupsd_user_can_edit_device(5))->toBeTrue()
			->and(apcupsd_user_can_edit_device(6))->toBeFalse()
			->and(apcupsd_user_can_edit_device(0))->toBeFalse();

		$GLOBALS['__test_realms'] = [3 => false];

		expect(apcupsd_user_can_edit_device(5))->toBeFalse();
	});

	it('keeps only the devices the user may change for Enable and Disable', function () {
		$GLOBALS['__test_allowed_devices'] = [5, 8];

		expect(apcupsd_editable_host_ids(['5', 6, '8']))->toBe([5, 8]);
	});
});

describe('linked device inputs', function () {
	$stored = ['type_id' => '1', 'hostname' => 'ups1.example', 'port' => '3551', 'timeout' => '5'];

	it('lists the settings the poller copies onto the device that the form changed', function () use ($stored) {
		expect(apcupsd_device_inputs_changed(['type_id' => '1', 'hostname' => 'evil.example', 'port' => 161, 'timeout' => 5], $stored))->toBe(['hostname', 'port'])
			->and(apcupsd_device_inputs_changed(['type_id' => '1', 'hostname' => 'ups1.example', 'port' => 3551, 'timeout' => 5], $stored))->toBe([]);
	});
});

describe('stored UPS secrets', function () {
	$stored = ['nut_password' => 'nutpw', 'snmp_password' => 'authpw', 'snmp_priv_passphrase' => 'privpw'];

	it('keeps each stored secret the form sent back blank', function () use ($stored) {
		$save = apcupsd_keep_stored_secrets(['nut_username' => 'monitor', 'nut_password' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => 'new'], $stored);

		expect($save['nut_password'])->toBe('nutpw')
			->and($save['snmp_password'])->toBe('authpw')
			->and($save['snmp_priv_passphrase'])->toBe('new');
	});

	it('leaves a new UPS blank and drops the NUT password with its username', function () use ($stored) {
		expect(apcupsd_keep_stored_secrets(['snmp_password' => ''], [])['snmp_password'])->toBe('')
			->and(apcupsd_keep_stored_secrets(['nut_username' => '', 'nut_password' => ''], $stored)['nut_password'])->toBe('');
	});
});

describe('UPSes page hardening', function () {
	$page = (string) file_get_contents(__DIR__ . '/../../upses.php');

	it('runs bulk actions only on POST, where Cacti checks its CSRF token', function () use ($page) {
		$body = substr($page, strpos($page, 'function form_actions(): void {'));

		expect(strpos($body, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {"))->toBeLessThan(strpos($body, 'selected_items'));
	});

	it('escapes every filter option value and encodes the filter in the paging links', function () use ($page) {
		expect($page)->not->toContain("print \"<option value='\" . \$key . \"'\"")
			->and($page)->toContain("html_nav_bar('upses.php?filter=' . urlencode((string) get_request_var('filter')),");
	});

	it('changes a device only with the rights to edit it', function () use ($page) {
		expect($page)->toContain("\$device_rights = \$save['host_id'] > 0 && apcupsd_user_can_edit_device((int) \$save['host_id']);")
			->and($page)->toContain('if ($device_rights && cacti_sizeof($host)) {')
			->and($page)->toContain('apcupsd_apply_device_state(apcupsd_editable_host_ids(apcupsd_linked_host_ids($selected_items)));')
			->and($page)->toContain('if ($host_id > 0 && !is_device_allowed($host_id)) {')
			->and($page)->toContain('$locked = apcupsd_device_inputs_changed($save, $stored);')
			->and($page)->toContain("raise_message('apcupsd_automation_denied',")
			->and($page)->toContain("\$fields_ups_edit[\$secret]['default'] = '';");
	});

	it('offers only the locations of devices the user may see, and never sends saved secrets to the browser', function () use ($page) {
		expect($page)->toContain('get_allowed_devices($sql_where,')
			->and($page)->toContain("foreach (['nut_password', 'snmp_password', 'snmp_priv_passphrase'] as \$secret) {")
			->and($page)->toContain('$save = apcupsd_keep_stored_secrets($save, $stored);');
	});
});
