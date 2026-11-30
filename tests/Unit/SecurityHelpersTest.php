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
