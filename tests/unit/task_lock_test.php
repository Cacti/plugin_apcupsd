<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Graph creation is serialized through Cacti's process registry when it is
 * cluster-safe, and through the named lock it always used otherwise
 * (Cacti/plugin_syslog#502). The registry functions of Cacti core are
 * stubbed here; with no registry state set they report it as not ready, so
 * the rest of the suite keeps the named lock.
 */

require_once __DIR__ . '/../../includes/functions.php';

if (!function_exists('cacti_process_registry_ensure_table')) {
	function cacti_process_registry_ensure_table() {
		return $GLOBALS['__test_registry']['ensure'] ?? false;
	}
}

if (!function_exists('register_process')) {
	function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
		$GLOBALS['__test_registry']['registered'][] = [$tasktype, $taskname, $taskid, $pid, $timeout];

		return task_lock_next_free();
	}
}

if (!function_exists('db_affected_rows')) {
	function db_affected_rows($db_conn = false) {
		$rows = $GLOBALS['__test_registry']['affected'] ?? 0;

		$GLOBALS['__test_registry']['affected'] = 0;

		return $rows;
	}
}

if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id($db_conn = false) {
		$GLOBALS['__test_registry']['insert_ids'] = ($GLOBALS['__test_registry']['insert_ids'] ?? 0) + 1;

		return $GLOBALS['__test_registry']['insert_id'] ?? 0;
	}
}

/** Each registration takes the next answer from 'free'; the last one repeats. */
function task_lock_next_free(): bool {
	$free = &$GLOBALS['__test_registry']['free'];

	return count($free) > 1 ? array_shift($free) : $free[0];
}

/**
 * A cluster-safe registry on a host-aware Cacti 1.2.x, where a won insert gets
 * row id 77. Waits run on a fake clock that advances by each pause instead
 * of sleeping.
 */
function task_lock_registry(array $free = [true], int $expired = 0): void {
	$GLOBALS['apcupsd_task_registry_api'] = 'ensure';
	$GLOBALS['__test_registry']           = [
		'ensure'     => true,
		'free'       => $free,
		'affected'   => $expired,
		'insert_id'  => '77',
		'registered' => [],
		'now'        => 1000.0,
		'paused'     => [],
	];

	$GLOBALS['apcupsd_task_lock_clock'] = function (int $usec): float {
		if ($usec > 0) {
			$GLOBALS['__test_registry']['paused'][] = $usec;
		}

		return $GLOBALS['__test_registry']['now'] += $usec / 1000000;
	};
}

/** The rows released by id, as [id, tasktype, taskname, taskid]. */
function task_lock_released(): array {
	return array_column(array_values(array_filter(task_lock_db_calls('DELETE FROM processes'), fn ($call) => !str_contains($call['sql'], 'UNIX_TIMESTAMP'))), 'params');
}

/** Cacti 1.3.0, whose processes table reports $engine and $task_key. */
function task_lock_cacti_13(string $engine, int $task_key, array $free = [true]): void {
	task_lock_registry($free);

	$GLOBALS['apcupsd_task_registry_api']   = 'hostname';
	$GLOBALS['__test_registry']['ensure']   = false;
	$GLOBALS['__test_registry']['checks']   = 0;

	apcupsd_test_mock_db('db_fetch_row', 'FROM information_schema.TABLES AS t', function () use ($engine, $task_key) {
		$GLOBALS['__test_registry']['checks']++;

		return ['engine' => $engine, 'task_key' => (string) $task_key];
	});
}

function task_lock_db_calls(string $prefix): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], $prefix)));
}

/** Records GET_LOCK/RELEASE_LOCK, answering GET_LOCK with $lock, and makes the poller's UPS lookup $lookup. */
function task_lock_named(string $lock, ?callable $lookup = null): void {
	$GLOBALS['__test_named'] = [];

	apcupsd_test_mock_db('db_fetch_cell_prepared', '_LOCK(', function ($sql, $params) use ($lock) {
		$GLOBALS['__test_named'][] = [$sql, $params];

		return str_contains($sql, 'GET_LOCK') ? $lock : '1';
	});

	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM apcupsd_ups AS ups', function () use ($lookup) {
		$GLOBALS['__test_registry']['work'] = ($GLOBALS['__test_registry']['work'] ?? 0) + 1;

		return $lookup ? $lookup() : [];
	});
}

/** Runs the poller's graph check, returning [result, exception message]. */
function task_lock_run_check(bool $forced): array {
	try {
		return [apcupsd_run_graph_check(1, $forced), null];
	} catch (RuntimeException $error) {
		return [null, $error->getMessage()];
	}
}

beforeEach(function () {
	apcupsd_test_reset_db_mocks();
	unset($GLOBALS['__test_registry'], $GLOBALS['__test_named'], $GLOBALS['apcupsd_task_registry_api'], $GLOBALS['apcupsd_task_registry_converted'], $GLOBALS['apcupsd_task_lock_clock'], $GLOBALS['apcupsd_graph_lock_registered'], $GLOBALS['apcupsd_task_lock_ids'], $GLOBALS['__test_readback']);
	$GLOBALS['__test_cacti_log'] = [];
	$GLOBALS['__test_db_calls']  = [];
});

afterEach(function () {
	unset($GLOBALS['__test_registry'], $GLOBALS['__test_named'], $GLOBALS['apcupsd_task_registry_api'], $GLOBALS['apcupsd_task_registry_converted'], $GLOBALS['apcupsd_task_lock_clock'], $GLOBALS['apcupsd_graph_lock_registered'], $GLOBALS['apcupsd_task_lock_ids'], $GLOBALS['__test_readback'], $GLOBALS['__test_config_options']['apcupsd_graph_check_1']);
});

describe('process registry helper', function () {
	it('leaves a Cacti whose registry is not cluster-safe on its named lock', function () {
		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeNull()
			->and($GLOBALS['__test_registry']['registered'] ?? [])->toBe([]);
	});

	it('registers the task for this process with its timeout', function () {
		task_lock_registry();

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeTrue()
			->and($GLOBALS['__test_registry']['registered'])->toBe([['apcupsd', 'graphs', 0, getmypid(), 3600]]);
	});

	it('keeps the named lock on Cacti 1.2.x whose registry is not host-aware', function () {
		task_lock_registry();
		$GLOBALS['apcupsd_task_registry_api'] = '';

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeNull()
			->and($GLOBALS['__test_registry']['registered'])->toBe([]);
	});

	it('detects a host-aware registry from the functions core offers', function () {
		task_lock_registry();
		unset($GLOBALS['apcupsd_task_registry_api']);

		// The suite stubs cacti_process_registry_ensure_table() but not cacti_process_registry_hostname(), as on 1.2.32
		expect(apcupsd_task_registry_api())->toBe('')
			->and(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeNull();
	});

	it('trusts only a registry that records each row\'s host', function (bool $host_aware, bool $ensure, string $api) {
		expect(apcupsd_task_registry_api_of($host_aware, $ensure))->toBe($api);
	})->with([
		'1.3.0'                           => [true, false, 'hostname'],
		'1.2.x with Cacti/cacti#9360'     => [true, true, 'ensure'],
		'1.2.32 without Cacti/cacti#9360' => [false, true, ''],
		'1.2.29 to 1.2.31'                => [false, false, ''],
	]);

	it('registers through core on Cacti 1.3.0 once its upgrade converted the table', function () {
		task_lock_cacti_13('InnoDB', 3);

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeTrue()
			->and($GLOBALS['__test_registry']['checks'])->toBe(1)
			->and($GLOBALS['__test_registry']['registered'])->toBe([['apcupsd', 'graphs', 0, getmypid(), 3600]])
			->and(task_lock_db_calls('INSERT IGNORE INTO processes'))->toBe([]);
	});

	it('reports a lost insert into a converted table as busy', function () {
		task_lock_cacti_13('InnoDB', 3, [false]);

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeFalse();
	});

	it('keeps the named lock on Cacti 1.3.0 until its upgrade converted the table', function (string $engine, int $task_key) {
		task_lock_cacti_13($engine, $task_key);

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeNull()
			->and($GLOBALS['__test_registry']['registered'])->toBe([]);
	})->with([
		'MEMORY'                   => ['MEMORY', 0],
		'InnoDB without the key'   => ['InnoDB', 0],
		'MEMORY with a stray key'  => ['MEMORY', 3],
	]);

	it('checks the table once per process', function () {
		task_lock_cacti_13('InnoDB', 3);

		apcupsd_task_lock('graphs', 0, 0, 3600);
		apcupsd_task_unlock('graphs', 0);
		apcupsd_task_lock('graphs', 0, 0, 3600);

		expect($GLOBALS['__test_registry']['checks'])->toBe(1);
	});

	it('treats an unreadable table check as not converted', function () {
		$GLOBALS['apcupsd_task_registry_api'] = '';

		expect(apcupsd_task_registry_converted())->toBeFalse();
	});

	it('tries once when it may not wait', function () {
		task_lock_registry([false]);
		// The real clock: a caller that may not wait never pauses.
		unset($GLOBALS['apcupsd_task_lock_clock']);
		$start = microtime(true);

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeFalse()
			->and($GLOBALS['__test_registry']['registered'])->toHaveCount(1)
			->and(microtime(true) - $start)->toBeLessThan(0.2);
	});

	it('waits for the holder until the deadline', function () {
		task_lock_registry([false]);
		$start = microtime(true);

		expect(apcupsd_task_lock('graphs', 0, 1, 3600))->toBeFalse()
			->and($GLOBALS['__test_registry']['now'] - 1000.0)->toBe(1.0)
			->and($GLOBALS['__test_registry']['paused'])->toBe(array_fill(0, 4, 250000))
			->and($GLOBALS['__test_registry']['registered'])->toHaveCount(5)
			->and(microtime(true) - $start)->toBeLessThan(0.5);
	});

	it('takes the task when the holder finishes during the wait', function () {
		task_lock_registry([false, false, true]);

		expect(apcupsd_task_lock('graphs', 0, 5, 3600))->toBeTrue()
			->and($GLOBALS['__test_registry']['registered'])->toHaveCount(3);
	});

	it('retires a holder that outlived its timeout on age alone', function () {
		task_lock_registry([false, true], 1);

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeTrue()
			->and($GLOBALS['__test_registry']['registered'])->toBe([
				['apcupsd', 'graphs', 0, getmypid(), 3600],
				['apcupsd', 'graphs', 0, getmypid(), 3600],
			]);

		$sweep = task_lock_db_calls('DELETE FROM processes');

		expect($sweep)->toHaveCount(1)
			->and($sweep[0]['sql'])->toContain('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()')
			->and($sweep[0]['params'])->toBe(['apcupsd', 'graphs', 0]);
	});

	it('makes one immediate retry per expiry sweep', function () {
		task_lock_registry([false], 1);

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeFalse()
			->and($GLOBALS['__test_registry']['registered'])->toHaveCount(2);
	});

	it('pauses for the time it is given and reads the time as a float', function () {
		$start = microtime(true);
		$now   = apcupsd_task_lock_clock(200000);

		expect(microtime(true) - $start)->toBeGreaterThanOrEqual(0.19)
			->and($now)->toBeFloat()
			->and($now)->toBeGreaterThanOrEqual($start + 0.19);
	});

	it('releases only the row it won, by id, so a successor with the same pid keeps its entry', function () {
		task_lock_registry();

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeTrue();

		apcupsd_task_unlock('graphs', 0);
		apcupsd_task_unlock('graphs', 0);

		expect(task_lock_released())->toBe([[77, 'apcupsd', 'graphs', 0]])
			->and(task_lock_db_calls('DELETE FROM processes')[0]['sql'])->not->toContain('pid')
			->and($GLOBALS['apcupsd_task_lock_ids']['graphs'])->toBe([]);
	});

	it('releases every task it still holds at shutdown, as a fatal error skips the caller\'s finally block', function () {
		task_lock_registry();

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeTrue()
			->and($GLOBALS['apcupsd_task_shutdown_registered'])->toBeTrue();

		apcupsd_task_unlock_all();
		apcupsd_task_unlock_all();

		expect(task_lock_released())->toBe([[77, 'apcupsd', 'graphs', 0]]);
	});

	it('renews only the row it won, by id, and nothing once it is released', function () {
		task_lock_registry();
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM processes', '1');

		expect(apcupsd_task_lock('graphs', 0, 0, 600))->toBeTrue()
			->and(apcupsd_task_renew('graphs', 0))->toBeTrue();

		apcupsd_task_unlock('graphs', 0);

		expect(apcupsd_task_renew('graphs', 0))->toBeFalse();

		$renewed = task_lock_db_calls('UPDATE processes');

		expect($renewed)->toHaveCount(1)
			->and($renewed[0]['sql'])->toContain('SET started = NOW()')
			->and($renewed[0]['params'])->toBe([77, 'apcupsd', 'graphs', 0]);
	});

	it('reports a lost task when its entry expired and was retired', function () {
		task_lock_registry();
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM processes', '0');

		expect(apcupsd_task_lock('graphs', 0, 0, 600))->toBeTrue()
			->and(apcupsd_task_renew('graphs', 0))->toBeFalse();
	});

	it('takes the id of its own winning insert instead of reading the row back', function () {
		task_lock_registry([false, true]);
		$GLOBALS['__test_readback'] = [];
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM processes', function ($sql) {
			$GLOBALS['__test_readback'][] = $sql;

			return '99';
		});

		expect(apcupsd_task_lock('graphs', 0, 5, 3600))->toBeTrue()
			->and($GLOBALS['__test_registry']['insert_ids'])->toBe(1)
			->and($GLOBALS['__test_readback'])->toBe([])
			->and($GLOBALS['apcupsd_task_lock_ids']['graphs'])->toBe([0 => 77]);
	});

	it('does not hold a task whose winning insert gave no usable id, and leaves the row to expire', function ($insert_id) {
		task_lock_registry();
		$GLOBALS['__test_registry']['insert_id'] = $insert_id;

		expect(apcupsd_task_lock('graphs', 0, 0, 3600))->toBeFalse()
			->and($GLOBALS['apcupsd_task_lock_ids']['graphs'] ?? [])->toBe([]);

		apcupsd_task_unlock('graphs', 0);

		expect(task_lock_released())->toBe([]);
	})->with(['zero' => 0, 'empty' => '', 'false' => false, 'negative' => -1, 'not a number' => 'abc']);
});

describe('graph creation lock on the process registry', function () {
	it('holds the graphs task instead of a named lock for the poller check', function (bool $forced, string $outcome) {
		task_lock_registry();

		if ($outcome === 'not due') {
			test_set_config_option('apcupsd_graph_check_1', time() - 60);
		}

		task_lock_named('1', function () use ($outcome) {
			if ($outcome === 'exception') {
				throw new RuntimeException('lookup failed');
			}

			return [];
		});

		[$result, $error] = task_lock_run_check($forced);

		expect($error)->toBe($outcome === 'exception' ? 'lookup failed' : null)
			->and($result === null)->toBe($outcome !== 'success' && !($forced && $outcome === 'not due'))
			->and($GLOBALS['__test_named'])->toBe([])
			->and($GLOBALS['__test_registry']['registered'])->toBe([['apcupsd', 'graphs', 0, getmypid(), APCUPSD_GRAPH_LOCK_TIMEOUT]])
			->and(task_lock_released())->toBe([[77, 'apcupsd', 'graphs', 0]])
			->and($GLOBALS)->not->toHaveKey('apcupsd_graph_lock_registered');
	})->with(['scheduled' => false, 'forced' => true])->with(['success', 'not due', 'exception']);

	it('renews the graphs task before each UPS it checks', function () {
		task_lock_registry();
		task_lock_named('1', fn () => [['id' => '5'], ['id' => '6']]);
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM processes', '1');
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', []);

		expect(task_lock_run_check(true)[0]['devices'])->toBe(2)
			->and(task_lock_db_calls('UPDATE processes'))->toHaveCount(3)
			->and(task_lock_released())->toBe([[77, 'apcupsd', 'graphs', 0]]);
	});

	it('stops creating graphs once the graphs task is lost, also between the templates of one device', function () {
		task_lock_registry();
		task_lock_named('1', fn () => [['id' => '5'], ['id' => '6']]);
		$GLOBALS['__test_renewals'] = 0;
		// Held for the first device, lost before its first template.
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM processes', fn () => ++$GLOBALS['__test_renewals'] === 1 ? '1' : '0');
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', [['id' => '9', 'name' => 'UPS Load']]);

		[$result] = task_lock_run_check(true);

		expect($result['devices'])->toBe(1)
			->and($result['created'])->toBe(0)
			->and(task_lock_db_calls('UPDATE processes'))->toHaveCount(2)
			->and($GLOBALS['__test_cacti_log'])->toContain('WARNING: The UPS graph creation lock expired and may be held by another process, so graph creation stopped');

		unset($GLOBALS['__test_renewals']);
	});

	it('retries an interrupted graph pass on the next scheduled poll', function () {
		task_lock_registry();
		task_lock_named('1', fn () => [['id' => '5']]);
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM processes', '0');
		$GLOBALS['__test_set_config_calls'] = [];

		[$pass] = task_lock_run_check(false);

		expect($GLOBALS['__test_set_config_calls'])->toBeEmpty()
			->and($pass['complete'])->toBeFalse();

		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM processes', '1');
		expect(task_lock_run_check(false)[0]['complete'])->toBeTrue()
			->and($GLOBALS['__test_set_config_calls'][0][0])->toBe('apcupsd_graph_check_1');
	});

	it('stops before the next UPS once the graphs task is lost', function () {
		task_lock_registry();
		task_lock_named('1', fn () => [['id' => '5'], ['id' => '6']]);
		$GLOBALS['__test_renewals'] = 0;
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM processes', fn () => ++$GLOBALS['__test_renewals'] === 1 ? '1' : '0');
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', []);

		expect(task_lock_run_check(true)[0]['devices'])->toBe(1);

		unset($GLOBALS['__test_renewals']);
	});

	it('needs no renewal of a named lock', function () {
		expect(apcupsd_graph_lock_renew())->toBeTrue();
	});

	it('skips the poller check after the same wait while another process holds the task', function (bool $forced, int $wait) {
		task_lock_registry([false]);
		task_lock_named('1');

		expect(task_lock_run_check($forced))->toBe([null, null])
			->and($GLOBALS['__test_registry']['now'] - 1000.0)->toBe((float) $wait)
			->and($GLOBALS['__test_registry']['work'] ?? 0)->toBe(0)
			->and(task_lock_released())->toBe([])
			->and($GLOBALS['__test_named'])->toBe([])
			->and($GLOBALS['__test_cacti_log'])->toContain('NOTE: Graph check skipped, another graph check is already running');
	})->with(['scheduled' => [false, 0], 'forced' => [true, 300]]);

	it('gives Run Graph Automation the same task after its 10 second wait', function (bool $free) {
		task_lock_registry([$free]);
		task_lock_named('1');

		expect(apcupsd_graph_lock(10))->toBe($free)
			->and($GLOBALS['__test_registry']['now'] - 1000.0)->toBe($free ? 0.0 : 10.0);

		if ($free) {
			apcupsd_graph_unlock();
		}

		expect(task_lock_released())->toBe($free ? [[77, 'apcupsd', 'graphs', 0]] : [])
			->and($GLOBALS['__test_named'])->toBe([]);
	})->with(['free' => true, 'held' => false]);
});

describe('graph creation lock without a cluster-safe registry', function () {
	it('takes and releases the named lock with each caller\'s wait', function (int $wait) {
		task_lock_named('1');

		expect(apcupsd_graph_lock($wait))->toBeTrue();

		apcupsd_graph_unlock();

		expect($GLOBALS['__test_named'])->toBe([
			['SELECT GET_LOCK(?, ?)', [APCUPSD_GRAPH_LOCK, $wait]],
			['SELECT RELEASE_LOCK(?)', [APCUPSD_GRAPH_LOCK]],
		])->and(task_lock_released())->toBe([]);
	})->with(['scheduled check' => 0, 'forced check' => 300, 'Run Graph Automation' => 10]);

	it('reports a named lock held elsewhere as busy', function () {
		task_lock_named('0');

		expect(apcupsd_graph_lock(10))->toBeFalse()
			->and($GLOBALS)->not->toHaveKey('apcupsd_graph_lock_registered');
	});
});

it('uses registry ownership for links and stops on a lost poll lease', function () {
	require_once dirname(__DIR__, 2) . '/includes/collection.php';
	task_lock_registry();
	expect(apcupsd_link_lock())->toBeTrue();
	apcupsd_link_unlock();
	apcupsd_test_mock_db('db_fetch_assoc_prepared', 'FROM apcupsd_ups', [['type_id' => 1, 'hostname' => 'bad host', 'port' => 0]]);
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM processes', '0');

	expect(apcupsd_poll_cycle(1))->toMatchArray(['attempted' => 1, 'failed' => 1, 'skipped' => 1])
		->and(task_lock_db_calls('START TRANSACTION'))->toBeEmpty();
});
