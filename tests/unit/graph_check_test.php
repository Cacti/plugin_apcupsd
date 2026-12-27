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

if (!function_exists('db_switch_remote_to_main')) {
	function db_switch_remote_to_main() {
		$GLOBALS['__test_graph_calls'][] = ['fn' => 'db_switch_remote_to_main'];

		return true;
	}
}

if (!function_exists('db_switch_main_to_local')) {
	function db_switch_main_to_local() {
		$GLOBALS['__test_graph_calls'][] = ['fn' => 'db_switch_main_to_local'];

		return true;
	}
}

function apcupsd_test_graph_calls(string $fn): array {
	return array_values(array_filter($GLOBALS['__test_graph_calls'], function ($call) use ($fn) {
		return $call['fn'] === $fn;
	}));
}

/*
 * Mocks GET_LOCK/RELEASE_LOCK, recording both, and the UPS device lookup so a
 * run that gets past the lock and schedule checks is visible as a
 * 'ups_lookup' call.
 */
function apcupsd_test_mock_graph_run(bool $lock_free): void {
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'GET_LOCK', function ($sql, $params) use ($lock_free) {
		$GLOBALS['__test_graph_calls'][] = ['fn' => 'get_lock', 'params' => $params];

		return $lock_free ? '1' : '0';
	});

	apcupsd_test_mock_db('db_fetch_cell_prepared', 'RELEASE_LOCK', function ($sql, $params) {
		$GLOBALS['__test_graph_calls'][] = ['fn' => 'release_lock', 'params' => $params];

		return '1';
	});

	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM apcupsd_ups AS ups', function ($sql, $params) {
		$GLOBALS['__test_graph_calls'][] = ['fn' => 'ups_lookup', 'params' => $params];

		return [];
	});
}

beforeEach(function () {
	apcupsd_test_reset_db_mocks();

	$GLOBALS['__test_graph_calls']       = [];
	$GLOBALS['__test_valid_templates']   = [];
	$GLOBALS['__test_failing_templates'] = [];
});

afterEach(function () {
	unset($GLOBALS['config']['connection'], $GLOBALS['remote_db_cnn_id'], $GLOBALS['__test_config_options']['apcupsd_graph_check_1'], $GLOBALS['__test_config_options']['apcupsd_graph_check_2']);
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

		expect(apcupsd_create_missing_graphs(7))->toBe(['created' => 2, 'skipped' => 1, 'details' => [
			"Device[7] Graph[101] created from Graph Template[1] 'UPSD - Load'",
			"Device[7] Graph Template[2] 'UPSD - Internal Temperature' skipped, its data sources returned no valid data",
			"Device[7] Graph[103] created from Graph Template[3] 'UPSD - Time Left'",
		], 'lost' => false]);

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

		expect(apcupsd_create_missing_graphs(7))->toBe(['created' => 0, 'skipped' => 0, 'details' => [], 'lost' => false]);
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

		expect(apcupsd_create_missing_graphs(7))->toBe(['created' => 0, 'skipped' => 1, 'details' => [
			"Device[7] Graph Template[4] 'UPSD - Battery Charge' graph creation failed",
		], 'lost' => false]);
		expect(apcupsd_test_graph_calls('push_out_host'))->toBe([]);
	});

	it('does nothing without a device', function () {
		expect(apcupsd_create_missing_graphs(0))->toBe(['created' => 0, 'skipped' => 0, 'details' => [], 'lost' => false]);
	});

	it('does not create a graph that was added while the template was being validated', function () {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', [
			['id' => '1', 'name' => 'UPSD - Load'],
		]);

		apcupsd_test_mock_db('db_fetch_cell_prepared', 'SELECT id FROM graph_local', '55');

		$GLOBALS['__test_valid_templates'] = [1];

		expect(apcupsd_create_missing_graphs(7))->toBe(['created' => 0, 'skipped' => 0, 'details' => [], 'lost' => false]);
		expect(apcupsd_test_graph_calls('create_complete_graph_from_template'))->toBe([]);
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

		$totals = apcupsd_check_ups_graphs(3);

		expect(array_diff_key($totals, ['details' => true]))->toBe(['devices' => 2, 'created' => 2, 'skipped' => 1, 'complete' => true]);
		expect($totals['details'])->toBe([
			"Device[7] Graph[101] created from Graph Template[1] 'UPSD - Load'",
			"Device[7] Graph Template[2] 'UPSD - Internal Temperature' skipped, its data sources returned no valid data",
			"Device[8] Graph[101] created from Graph Template[1] 'UPSD - Load'",
		]);
		expect($captured['sql'])->toContain("ups.enabled = 'on'");
		expect($captured['sql'])->toContain('INNER JOIN host AS h');
		expect($captured['params'])->toBe([3]);
	});
});

describe('apcupsd_run_graph_check', function () {
	it('runs a due check under the lock and releases it', function () {
		apcupsd_test_mock_graph_run(true);

		expect(apcupsd_run_graph_check(1, false))->toBe(['devices' => 0, 'created' => 0, 'skipped' => 0, 'details' => [], 'complete' => true]);
		expect(array_column($GLOBALS['__test_graph_calls'], 'fn'))->toBe(['get_lock', 'ups_lookup', 'release_lock']);
		expect(apcupsd_test_graph_calls('get_lock')[0]['params'])->toBe([APCUPSD_GRAPH_LOCK, 0]);
	});

	it('skips a check that is not due yet but still releases the lock', function () {
		test_set_config_option('apcupsd_graph_check_1', time() - 60);
		apcupsd_test_mock_graph_run(true);

		expect(apcupsd_run_graph_check(1, false))->toBeNull();
		expect(array_column($GLOBALS['__test_graph_calls'], 'fn'))->toBe(['get_lock', 'release_lock']);
	});

	it('runs a forced check even when not due, waiting for the lock', function () {
		test_set_config_option('apcupsd_graph_check_1', time() - 60);
		apcupsd_test_mock_graph_run(true);

		expect(apcupsd_run_graph_check(1, true))->not->toBeNull();
		expect(apcupsd_test_graph_calls('ups_lookup'))->toHaveCount(1);
		expect(apcupsd_test_graph_calls('get_lock')[0]['params'])->toBe([APCUPSD_GRAPH_LOCK, 300]);
	});

	it('skips the check when another one holds the lock', function () {
		apcupsd_test_mock_graph_run(false);

		expect(apcupsd_run_graph_check(1, true))->toBeNull();
		expect(array_column($GLOBALS['__test_graph_calls'], 'fn'))->toBe(['get_lock']);
	});

	it('creates graphs in the main database on a remote collector and switches back', function () {
		$GLOBALS['config']['connection'] = 'online';
		$GLOBALS['remote_db_cnn_id']     = new stdClass();
		apcupsd_test_mock_graph_run(true);

		expect(apcupsd_run_graph_check(2, false))->not->toBeNull();
		expect(array_column($GLOBALS['__test_graph_calls'], 'fn'))->toBe(['db_switch_remote_to_main', 'get_lock', 'ups_lookup', 'release_lock', 'db_switch_main_to_local']);
		expect(apcupsd_test_graph_calls('ups_lookup')[0]['params'])->toBe([2]);
	});

	it('skips the check on a remote collector without a main database connection', function () {
		$GLOBALS['config']['connection'] = 'offline';
		apcupsd_test_mock_graph_run(true);

		expect(apcupsd_run_graph_check(2, true))->toBeNull();
		expect($GLOBALS['__test_graph_calls'])->toBe([]);
	});
});

describe('graph check wiring', function () {
	$poller = (string) file_get_contents(__DIR__ . '/../../poller_apcupsd.php');
	$upses  = (string) file_get_contents(__DIR__ . '/../../upses.php');

	it('accepts --graphs to run the check on demand', function () use ($poller) {
		expect($poller)->toContain("case '--graphs':");
		expect($poller)->toContain('$graphs = true;');
	});

	it('runs the check from the poller every cycle, which applies the daily schedule', function () use ($poller) {
		expect($poller)->toContain("\$graph_totals = apcupsd_run_graph_check((int) \$config['poller_id'], \$graphs);");
	});

	it('prints each graph created or template skipped in debug mode', function () use ($poller) {
		expect($poller)->toContain("foreach (\$graph_totals['details'] as \$detail) {\n\t\tdebug(\$detail);");
	});

	it('runs Run Graph Automation under the same lock', function () use ($upses) {
		expect($upses)->toContain('if (!apcupsd_graph_lock(10)) {');
		expect($upses)->toContain('apcupsd_graph_unlock();');
		expect(strpos($upses, 'apcupsd_graph_lock(10)'))->toBeLessThan(strpos($upses, 'automation_update_device($host_id);'));
	});
});

it('leaves the schedule due when a graph lookup fails', function (string $query) {
	apcupsd_test_mock_graph_run(true);
	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM apcupsd_ups AS ups', [['id' => 1]]);
	apcupsd_test_mock_db('db_fetch_assoc_prepared', $query, false);
	$GLOBALS['__test_set_config_calls'] = [];

	expect(apcupsd_run_graph_check(1, true)['complete'])->toBeFalse()
		->and($GLOBALS['__test_set_config_calls'])->toBeEmpty();
})->with(['hosts' => 'FROM apcupsd_ups AS ups', 'templates' => 'FROM graph_templates AS gt']);
