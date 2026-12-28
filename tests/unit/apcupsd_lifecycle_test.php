<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the plugin lifecycle contract functions in setup.php:
 * plugin_apcupsd_check_config(), plugin_apcupsd_upgrade(),
 * plugin_apcupsd_uninstall(), and apcupsd_check_upgrade().
 *
 * apcupsd_check_upgrade() include_once()s Cacti core's database.php/
 * functions.php via $config['library_path'], so that is pointed at
 * throwaway empty stub files for the duration of these tests.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	// Define apcupsd_upgrade_tables() etc. from the real checkout so
	// apcupsd_check_upgrade() can run while base_path is sandboxed for the prune.
	require_once dirname(__DIR__, 2) . '/includes/database.php';

	apcupsd_test_library();
});

beforeEach(function () {
	apcupsd_test_reset_db_mocks();
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'information_schema.COLUMNS', 5);
	$GLOBALS['__test_db_calls']           = array();
	$GLOBALS['__test_enabled_hooks_calls'] = array();
	$GLOBALS['__test_table_exists']        = array();
	$GLOBALS['__test_db_update_table_result'] = true;
	$_SERVER['PHP_SELF']                  = '/upses.php';

	// Sandbox base_path (minimal INFO + empty includes/database.php stub) so any
	// upgrade-path test runs apcupsd_prune_files() against a throwaway
	// tree, never the real checkout.
	$GLOBALS['__apcupsd_base_restore'] = $GLOBALS['config']['base_path'];
	$base = apcupsd_test_directory();
	mkdir($base . '/plugins/apcupsd/includes', 0777, true);
	file_put_contents($base . '/plugins/apcupsd/INFO', "[info]\nversion = 9.9.9\nname = apcupsd\nlongname = APC UPS Daemon\nauthor = x\nhomepage = x\n");
	file_put_contents($base . '/plugins/apcupsd/includes/database.php', "<?php\n");
	$GLOBALS['config']['base_path'] = $base;
});

afterEach(function () {
	if (isset($GLOBALS['__apcupsd_base_restore'])) {
		$GLOBALS['config']['base_path'] = $GLOBALS['__apcupsd_base_restore'];
	}
});

it('reports the config as always valid', function () {
	expect(plugin_apcupsd_check_config())->toBeTrue();
});

it('reports that no upgrade is pending', function () {
	expect(plugin_apcupsd_upgrade())->toBeTrue();
});

it('drops both plugin tables on uninstall', function () {
	plugin_apcupsd_uninstall();

	$drops = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && stripos($call['sql'], 'DROP TABLE') !== false;
	});

	expect($drops)->toHaveCount(2);
});

it('skips the version check on pages that do not need it', function (string $page) {
	$_SERVER['PHP_SELF'] = $page;

	apcupsd_check_upgrade();

	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($GLOBALS['__test_enabled_hooks_calls'])->toBeEmpty();
})->with([
	'another page'                                => '/graphs.php',
	'the dashboards, guarded by the realm it adds' => '/plugins/apcupsd/apcupsd.php',
]);

it('re-enables hooks and updates plugin_config when the version drifts', function () {
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'plugin_config', '0.0.0');

	apcupsd_check_upgrade();

	expect($GLOBALS['__test_enabled_hooks_calls'])->toBe(array('apcupsd'));

	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	}));

	expect($updates)->toHaveCount(1);
});

it('persists the new version after reconciling existing tables', function () {
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'plugin_config', '0.0.0');
	$GLOBALS['__test_table_exists'] = array('apcupsd_ups' => true, 'apcupsd_ups_stats' => true);

	apcupsd_check_upgrade();

	$reconciled = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_update_table';
	});

	expect($reconciled)->toHaveCount(2);

	$updates = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	});

	expect($updates)->toHaveCount(1);
});

it('leaves plugin_config unchanged when a schema reconciliation fails', function () {
	$GLOBALS['__test_cacti_log'] = array();

	apcupsd_test_mock_db('db_fetch_cell_prepared', 'plugin_config', '0.0.0');
	$GLOBALS['__test_table_exists']           = array('apcupsd_ups' => true, 'apcupsd_ups_stats' => true);
	$GLOBALS['__test_db_update_table_result'] = false;

	apcupsd_check_upgrade();

	$updates = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	});

	expect($updates)->toBeEmpty();

	$warned = array_filter($GLOBALS['__test_cacti_log'], function ($line) {
		return stripos($line, 'schema reconciliation failed') !== false;
	});

	expect($warned)->not->toBeEmpty();
});

it('does nothing when the stored version already matches the plugin version', function () {
	$info = plugin_apcupsd_version();

	apcupsd_test_mock_db('db_fetch_cell_prepared', 'plugin_config', $info['version']);

	apcupsd_check_upgrade();

	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($GLOBALS['__test_enabled_hooks_calls'])->toBeEmpty();
});

it('requires the widened port and complete observation schema', function () {
	$GLOBALS['__test_table_exists'] = ['apcupsd_ups' => true];
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'information_schema.COLUMNS', 4);
	expect(apcupsd_upgrade_tables())->toBeFalse();
});

it('flags possible port clipping without guessing the old port', function () {
	$GLOBALS['__test_table_exists'] = ['apcupsd_ups' => true];
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'snmp_port = ?', 1);
	expect(apcupsd_upgrade_tables())->toBeTrue()
		->and(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('port 255');
});

describe('poller self-upgrade', function () {
	$columns = function (array $skip = []): array {
		$rows = [];

		foreach (['apcupsd_ups' => apcupsd_ups_table_data(), 'apcupsd_ups_stats' => apcupsd_ups_stats_table_data()] as $table => $data) {
			foreach ($data['columns'] as $column) {
				if (!in_array($table . '.' . $column['name'], $skip, true)) {
					$rows[] = ['table_name' => $table, 'column_name' => $column['name']];
				}
			}
		}

		return $rows;
	};

	$calls = function (string $fn, string $sql = ''): array {
		return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) use ($fn, $sql) {
			return $call['fn'] === $fn && ($sql === '' || stripos($call['sql'], $sql) !== false);
		}));
	};

	// Missing on the first read, present once the upgrade has run.
	$added = function () use ($columns) {
		$reads = 0;

		return function () use ($columns, &$reads) {
			return $reads++ === 0 ? $columns(['apcupsd_ups.config_revision']) : $columns();
		};
	};

	beforeEach(function () {
		$GLOBALS['__test_cacti_log']    = [];
		$GLOBALS['__test_table_exists'] = ['apcupsd_ups' => true, 'apcupsd_ups_stats' => true];
		$_SERVER['PHP_SELF']            = '/var/www/html/cacti/plugins/apcupsd/poller_apcupsd.php';
	});

	it('polls without upgrading when the schema and version are current', function () use ($columns, $calls) {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'information_schema.COLUMNS', $columns());
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'plugin_config', plugin_apcupsd_version()['version']);

		expect(apcupsd_poller_check_upgrade(1))->toBeTrue()
			->and($calls('db_update_table'))->toBeEmpty()
			->and($GLOBALS['__test_cacti_log'])->toBeEmpty();
	});

	it('runs the full upgrade from the poller when a column is missing after a code update', function () use ($added, $calls) {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'information_schema.COLUMNS', $added());
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'plugin_config', '2.0.2');

		expect(apcupsd_poller_check_upgrade(1))->toBeTrue()
			->and($calls('db_update_table'))->toHaveCount(2)
			->and($calls('db_execute_prepared', 'UPDATE plugin_config'))->toHaveCount(1)
			->and($GLOBALS['__test_enabled_hooks_calls'])->toBe(['apcupsd'])
			->and(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('apcupsd_ups.config_revision');
	});

	it('adds a missing column even when the stored version already matches', function () use ($added, $calls) {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'information_schema.COLUMNS', $added());
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'plugin_config', plugin_apcupsd_version()['version']);

		expect(apcupsd_poller_check_upgrade(1))->toBeTrue()
			->and($calls('db_update_table'))->toHaveCount(2)
			->and($calls('db_execute_prepared', 'UPDATE plugin_config'))->toBeEmpty();
	});

	it('only reconciles tables on a remote collector and skips polling while a column is still missing', function () use ($columns, $calls) {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'information_schema.COLUMNS', $columns(['apcupsd_ups.config_revision']));
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'plugin_config', '0.0.0');

		expect(apcupsd_poller_check_upgrade(2))->toBeFalse()
			->and($calls('db_update_table'))->toHaveCount(2)
			->and($calls('db_execute_prepared', 'UPDATE plugin_config'))->toBeEmpty()
			->and($GLOBALS['__test_enabled_hooks_calls'])->toBeEmpty()
			->and(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('UPS polling is skipped');
	});

	it('retries a column type change that did not take even though every column exists', function () use ($columns, $calls) {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'information_schema.COLUMNS', $columns());
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'information_schema.COLUMNS', 4);

		expect(apcupsd_poller_check_upgrade(2))->toBeFalse()
			->and($calls('db_update_table'))->toHaveCount(2)
			->and(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('UPS polling is skipped');
	});

	it('finishes an interrupted config_revision backfill before polling', function () use ($columns, $calls) {
		$reads = 0;
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'information_schema.COLUMNS', $columns());
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'WHERE config_revision = ?', function () use (&$reads) {
			return $reads++ === 0 ? 3 : 0;
		});

		expect(apcupsd_poller_check_upgrade(2))->toBeTrue()
			->and($calls('db_execute_prepared', 'SET config_revision'))->toHaveCount(1);
	});

	it('does not poll when the configuration revision count cannot be read', function () use ($columns) {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'information_schema.COLUMNS', $columns());
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'WHERE config_revision = ?', false);

		expect(apcupsd_poller_check_upgrade(2))->toBeFalse()
			->and(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('UPS polling is skipped');
	});

	it('does not poll when the plugin columns cannot be read', function () {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'information_schema.COLUMNS', false);

		expect(apcupsd_missing_columns())->toBeNull()
			->and(apcupsd_poller_check_upgrade(2))->toBeFalse();
	});

	it('skips polling when the main poller upgrade fails to reconcile a table', function () use ($columns, $calls) {
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'information_schema.COLUMNS', $columns());
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'plugin_config', '2.0.2');
		$GLOBALS['__test_db_update_table_result'] = false;

		expect(apcupsd_poller_check_upgrade(1))->toBeFalse()
			->and($calls('db_execute_prepared', 'UPDATE plugin_config'))->toBeEmpty()
			->and(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('UPS polling is skipped');
	});
});
