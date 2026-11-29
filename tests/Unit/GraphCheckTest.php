<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The poller checks UPS devices for missing graphs once a day (or on demand
 * with --graphs) and only creates a graph when Cacti's test_data_sources()
 * says its data sources return valid data for the device.
 */

require_once __DIR__ . '/../../includes/functions.php';

if (!function_exists('test_data_sources')) {
	function test_data_sources($graph_template_id, $host_id, $snmp_query_id = 0, $snmp_index = '', $values = []) {
		$GLOBALS['__test_graph_calls'][] = ['fn' => 'test_data_sources', 'graph_template_id' => $graph_template_id, 'host_id' => $host_id];

		return in_array($graph_template_id, $GLOBALS['__test_valid_templates'], true);
	}
}

if (!function_exists('create_complete_graph_from_template')) {
	function create_complete_graph_from_template($graph_template_id, $host_id, $snmp_query_array, &$suggested_vals) {
		$GLOBALS['__test_graph_calls'][] = ['fn' => 'create_complete_graph_from_template', 'graph_template_id' => $graph_template_id, 'host_id' => $host_id];

		if (in_array($graph_template_id, $GLOBALS['__test_failing_templates'], true)) {
			return false;
		}

		return ['local_graph_id' => 100 + $graph_template_id, 'local_data_id' => [200 + $graph_template_id]];
	}
}

if (!function_exists('push_out_host')) {
	function push_out_host($host_id, $local_data_id = 0, $data_template_id = 0) {
		$GLOBALS['__test_graph_calls'][] = ['fn' => 'push_out_host', 'host_id' => $host_id, 'local_data_id' => $local_data_id];
	}
}

function apcupsd_test_graph_calls(string $fn): array {
	return array_values(array_filter($GLOBALS['__test_graph_calls'], function ($call) use ($fn) {
		return $call['fn'] === $fn;
	}));
}

beforeEach(function () {
	apcupsd_test_reset_db_mocks();

	$GLOBALS['__test_graph_calls']       = [];
	$GLOBALS['__test_valid_templates']   = [];
	$GLOBALS['__test_failing_templates'] = [];
});

describe('apcupsd_graph_check_due', function () {
	it('is due when the check has never run or the stored time is unusable', function () {
		foreach (['', null, 'abc', 0, -5] as $last_run) {
			expect(apcupsd_graph_check_due($last_run, 1000000))->toBeTrue();
		}
	});

	it('is due when the stored time is in the future so a clock change cannot postpone it', function () {
		expect(apcupsd_graph_check_due(1000500, 1000000))->toBeTrue();
	});

	it('is due only once a day has passed', function () {
		expect(apcupsd_graph_check_due(1000000, 1000000 + 86399))->toBeFalse();
		expect(apcupsd_graph_check_due('1000000', 1000000 + 86400))->toBeTrue();
	});
});

describe('apcupsd_create_missing_graphs', function () {
	it('creates only the graphs whose data sources return valid data', function () {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', [
			['id' => '1', 'name' => 'UPSD - Load'],
			['id' => '2', 'name' => 'UPSD - Internal Temperature'],
			['id' => '3', 'name' => 'UPSD - Time Left'],
		]);

		$GLOBALS['__test_valid_templates'] = [1, 3];

		expect(apcupsd_create_missing_graphs(7))->toBe(['created' => 2, 'skipped' => 1]);

		expect(array_column(apcupsd_test_graph_calls('test_data_sources'), 'graph_template_id'))->toBe([1, 2, 3]);
		expect(array_column(apcupsd_test_graph_calls('create_complete_graph_from_template'), 'graph_template_id'))->toBe([1, 3]);
		expect(array_column(apcupsd_test_graph_calls('push_out_host'), 'local_data_id'))->toBe([201, 203]);
	});

	it('only considers the device templates that have no graph yet', function () {
		$captured = null;

		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', function ($sql, $params) use (&$captured) {
			$captured = ['sql' => $sql, 'params' => $params];

			return [];
		});

		expect(apcupsd_create_missing_graphs(7))->toBe(['created' => 0, 'skipped' => 0]);
		expect($captured['sql'])->toContain('INNER JOIN host_graph AS hg');
		expect($captured['sql'])->toContain('FROM graph_local AS gl');
		expect($captured['params'])->toBe([7, 7]);
		expect($GLOBALS['__test_graph_calls'])->toBe([]);
	});

	it('counts a graph that fails to be created as skipped', function () {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', [
			['id' => '4', 'name' => 'UPSD - Battery Charge'],
		]);

		$GLOBALS['__test_valid_templates']   = [4];
		$GLOBALS['__test_failing_templates'] = [4];

		expect(apcupsd_create_missing_graphs(7))->toBe(['created' => 0, 'skipped' => 1]);
		expect(apcupsd_test_graph_calls('push_out_host'))->toBe([]);
	});

	it('does nothing without a device', function () {
		expect(apcupsd_create_missing_graphs(0))->toBe(['created' => 0, 'skipped' => 0]);
	});
});

describe('apcupsd_check_ups_graphs', function () {
	it('checks the devices of the enabled UPSes on the given poller and totals the results', function () {
		$captured = null;

		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM apcupsd_ups AS ups', function ($sql, $params) use (&$captured) {
			$captured = ['sql' => $sql, 'params' => $params];

			return [['id' => '7'], ['id' => '8']];
		});

		apcupsd_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM graph_templates AS gt') !== false && $params === [7, 7];
		}, [['id' => '1', 'name' => 'UPSD - Load'], ['id' => '2', 'name' => 'UPSD - Internal Temperature']]);

		apcupsd_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM graph_templates AS gt') !== false && $params === [8, 8];
		}, [['id' => '1', 'name' => 'UPSD - Load']]);

		$GLOBALS['__test_valid_templates'] = [1];

		expect(apcupsd_check_ups_graphs(3))->toBe(['devices' => 2, 'created' => 2, 'skipped' => 1]);
		expect($captured['sql'])->toContain("ups.enabled = 'on'");
		expect($captured['sql'])->toContain('INNER JOIN host AS h');
		expect($captured['params'])->toBe([3]);
	});
});

describe('poller_apcupsd.php graph check wiring', function () {
	$poller = (string) file_get_contents(__DIR__ . '/../../poller_apcupsd.php');

	it('accepts --graphs to run the check on demand', function () use ($poller) {
		expect($poller)->toContain("case '--graphs':");
		expect($poller)->toContain('$graphs = true;');
	});

	it('runs the check when requested or once a day per poller', function () use ($poller) {
		expect($poller)->toContain("\$graph_check_option = 'apcupsd_graph_check_' . \$config['poller_id'];");
		expect($poller)->toContain('if ($graphs || apcupsd_graph_check_due(read_config_option($graph_check_option, true), time())) {');
		expect($poller)->toContain('apcupsd_check_ups_graphs((int) $config[\'poller_id\']);');
	});
});
