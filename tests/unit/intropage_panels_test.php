<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The Fleet Dashboard cards published as Intropage panels: the Site scope
 * contract, the panel definitions against Intropage's registration limits, the
 * hash-checked sync, the alarm mapping and the panel size fallback. Intropage's
 * registration API is stubbed and records each call in
 * $GLOBALS['__test_intropage'].
 */

if (!function_exists('number_format_i18n')) {
	function number_format_i18n($number, $decimals = 0) {
		return number_format((float) $number, (int) $decimals, '.', ',');
	}
}

if (!function_exists('intropage_register_panel')) {
	function intropage_register_panel(array $panel) {
		$GLOBALS['__test_intropage']['registered'][] = $panel['panel_id'];

		return $GLOBALS['__test_intropage']['result'][$panel['panel_id']] ?? true;
	}
}

if (!function_exists('intropage_registration_request_var_types')) {
	function intropage_registration_request_var_types(): array {
		$types = ['integer' => '', 'numeric' => '', 'boolean' => '', 'alphanumeric' => '', 'string' => ''];

		if (!empty($GLOBALS['__test_intropage_numeric_list'])) {
			$types['numeric_list'] = '';
		}

		return $types;
	}
}

if (!function_exists('intropage_get_panel_registrations')) {
	function intropage_get_panel_registrations(string $plugin = ''): array {
		return $GLOBALS['__test_intropage']['current'] ?? [];
	}
}

if (!function_exists('intropage_unregister_panel')) {
	function intropage_unregister_panel(string $panel_id): bool {
		$GLOBALS['__test_intropage']['unregistered'][] = $panel_id;

		return true;
	}
}

if (!function_exists('intropage_unregister_plugin_panels')) {
	function intropage_unregister_plugin_panels(string $plugin): int {
		$GLOBALS['__test_intropage']['unregistered_plugin'][] = $plugin;

		return 0;
	}
}

if (!function_exists('save_panel_result')) {
	function save_panel_result(array $panel, int $user_id = 0): void {
		$GLOBALS['__test_intropage']['saved'][] = ['panel' => $panel, 'user_id' => $user_id];
	}
}

// Stand in for lib/timespan_settings.php, so the fleet readings need no session.
if (!function_exists('initialize_timespan')) {
	function initialize_timespan(&$timespan) {
		return true;
	}
}

if (!function_exists('get_current_graph_start')) {
	function get_current_graph_start() {
		return time() - 86400;
	}
}

if (!function_exists('get_current_graph_end')) {
	function get_current_graph_end() {
		return time();
	}
}

/**
 * Point Cacti's base path at a throwaway tree whose lib/rrd.php and
 * lib/poller.php are stubs, since the real ones cannot load beside the test
 * stubs. Returns the previous base path.
 *
 * @return string
 */
function apcupsd_test_intropage_root(): string {
	$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'apcupsd-intropage';

	foreach (['lib', 'plugins/apcupsd'] as $dir) {
		if (!is_dir($root . '/' . $dir)) {
			mkdir($root . '/' . $dir, 0777, true);
		}
	}

	copy(__DIR__ . '/../../INFO', $root . '/plugins/apcupsd/INFO');

	file_put_contents($root . '/lib/rrd.php', "<?php\n");
	file_put_contents($root . '/lib/poller.php', "<?php\nif (!function_exists('exec_background')) {\n\tfunction exec_background(\$command, \$args = '') {\n\t\t\$GLOBALS['__test_exec_background'][] = [\$command, \$args];\n\t}\n}\n");

	$previous = $GLOBALS['config']['base_path'];

	$GLOBALS['config']['base_path'] = $root;

	return $previous;
}

/**
 * Simulate Intropage's row limit, doubling or tripling it for taller panels.
 *
 * @return void
 */
function apcupsd_test_define_panel_lines(): void {
	if (!function_exists('get_panel_lines_count')) {
		function get_panel_lines_count(string $height, int $user_id): int {
			$lines = $GLOBALS['__test_panel_lines'][$user_id] ?? 5;

			return $height === 'double' ? $lines * 2 : ($height === 'triple' ? $lines * 3 : $lines);
		}
	}
}

require_once __DIR__ . '/../../setup.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/dashboard.php';
require_once __DIR__ . '/../../includes/intropage.php';

beforeEach(function () {
	$GLOBALS['__test_intropage']        = [];
	$GLOBALS['__test_set_config_calls'] = [];
	$GLOBALS['__test_cacti_log']        = [];

	apcupsd_test_reset_db_mocks();
	unset($GLOBALS['apcupsd_dashboard_allowed_sql']);
});

afterEach(function () {
	$GLOBALS['__test_config_options'] = [];

	apcupsd_test_reset_db_mocks();
	unset($GLOBALS['__test_realms'], $GLOBALS['__test_allowed_devices']);
});

describe('Site scope', function () {
	it('normalizes Site lists to unique sorted ids, with -1 or nothing meaning All Sites', function () {
		expect(apcupsd_fleet_normalize_sites('3,7,0'))->toBe([0, 3, 7]);
		expect(apcupsd_fleet_normalize_sites([7, '3', 3]))->toBe([3, 7]);
		expect(apcupsd_fleet_normalize_sites(' 5 , abc,2.5, 4'))->toBe([4, 5]);
		expect(apcupsd_fleet_normalize_sites(5))->toBe([5]);
		expect(apcupsd_fleet_normalize_sites('-1'))->toBe([]);
		expect(apcupsd_fleet_normalize_sites('3,-1'))->toBe([]);
		expect(apcupsd_fleet_normalize_sites(''))->toBe([]);
		expect(apcupsd_fleet_sites_param([0, 3]))->toBe('0,3');
		expect(apcupsd_fleet_sites_param([]))->toBe('-1');
	});

	it('combines Sites and No Site in one placeholder-bound condition', function () {
		$GLOBALS['apcupsd_dashboard_allowed_sql'] = '';

		[$where, $params] = apcupsd_fleet_scope('7,0,3');

		expect($where)->toBe('(ups.site_id IN (?, ?) OR (ups.site_id = 0 OR NOT EXISTS (SELECT 1 FROM sites AS fs WHERE fs.id = ups.site_id)))');
		expect($params)->toBe([3, 7]);
		expect(apcupsd_fleet_scope('0'))->toBe(['(ups.site_id = 0 OR NOT EXISTS (SELECT 1 FROM sites AS fs WHERE fs.id = ups.site_id))', []]);
	});
});

describe('panel definitions', function () {
	it('defines one panel per fleet card within Intropage\'s registration limits', function () {
		$panels = apcupsd_intropage_panels();
		$ids    = array_column($panels, 'panel_id');

		expect($ids)->toBe(array_keys(apcupsd_intropage_cards()));
		expect(array_values(apcupsd_intropage_cards()))->toBe(apcupsd_fleet_available_cards());
		expect(array_unique($ids))->toHaveCount(count($panels));

		foreach ($panels as $panel) {
			expect(preg_match('/^[a-z0-9_]{1,50}$/', $panel['panel_id']))->toBe(1);
			expect(is_numeric($panel['panel_id']))->toBeFalse();
			expect(strlen($panel['name']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['description']))->toBeLessThanOrEqual(200);
			expect(strlen($panel['class']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['update_func']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['width']))->toBeLessThanOrEqual(20);
			expect(function_exists($panel['update_func']))->toBeTrue();
			expect($panel['include_file'])->toBe('plugins/apcupsd/includes/intropage.php');
			expect($panel['request_vars'])->toBe([['name' => 'site', 'type' => apcupsd_intropage_site_var_type(), 'required' => false, 'default' => '-1']]);
		}

		$by_id = array_column($panels, null, 'panel_id');

		foreach (['overview', 'status', 'readings', 'power', 'gauges'] as $key) {
			expect($by_id['apcupsd_fleet_' . $key]['width'])->toBe('quarter-panel');
		}

		expect($by_id['apcupsd_fleet_upses']['width'])->toBe('half-panel');
		expect(array_unique(array_column($panels, 'height')))->toBe(['normal']);
	});
});

describe('site request variable type', function () {
	afterEach(function () {
		unset($GLOBALS['__test_intropage_numeric_list']);
	});

	it('declares site as a string for an Intropage without numeric_list', function () {
		expect(apcupsd_intropage_site_var_type())->toBe('string');
		expect(apcupsd_intropage_panels()[0]['request_vars'][0]['type'])->toBe('string');
	});

	it('declares site as a numeric_list once Intropage supports it, changing the sync hash', function () {
		$before = hash('sha256', json_encode(apcupsd_intropage_panels()));

		$GLOBALS['__test_intropage_numeric_list'] = true;

		expect(apcupsd_intropage_site_var_type())->toBe('numeric_list');
		expect(apcupsd_intropage_panels()[0]['request_vars'][0])->toBe(['name' => 'site', 'type' => 'numeric_list', 'required' => false, 'default' => '-1']);
		expect(hash('sha256', json_encode(apcupsd_intropage_panels())))->not->toBe($before);
	});
});

describe('panel sync', function () {
	it('skips registering while the stored hash matches and every panel is registered', function () {
		$panels = apcupsd_intropage_panels();
		$hash   = hash('sha256', json_encode($panels) . plugin_apcupsd_version()['version']);

		test_set_config_option('apcupsd_intropage_sync', $hash);
		$GLOBALS['__test_intropage']['current'] = array_map(function ($panel) {
			return ['panel_id' => $panel['panel_id']];
		}, $panels);

		apcupsd_intropage_sync();

		expect($GLOBALS['__test_intropage']['registered'] ?? [])->toBe([]);

		apcupsd_intropage_sync(true);

		expect($GLOBALS['__test_intropage']['registered'])->toBe(array_column($panels, 'panel_id'));
		expect($GLOBALS['__test_set_config_calls'])->toBe([['apcupsd_intropage_sync', $hash]]);
	});

	it('re-registers when a panel is missing and withdraws panels no longer defined', function () {
		$panels = apcupsd_intropage_panels();

		test_set_config_option('apcupsd_intropage_sync', hash('sha256', json_encode($panels) . plugin_apcupsd_version()['version']));
		$GLOBALS['__test_intropage']['current'] = [['panel_id' => 'apcupsd_fleet_overview'], ['panel_id' => 'apcupsd_fleet_retired']];

		apcupsd_intropage_sync();

		expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(count($panels));
		expect($GLOBALS['__test_intropage']['unregistered'])->toBe(['apcupsd_fleet_retired']);
	});

	it('keeps the hash unset and logs when Intropage rejects a panel', function () {
		$GLOBALS['__test_intropage']['result']['apcupsd_fleet_power'] = ['The name is too long.'];

		apcupsd_intropage_sync();

		expect($GLOBALS['__test_set_config_calls'])->toBe([]);
		expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('apcupsd_fleet_power: The name is too long.');
	});

	it('re-syncs from the poller before launching the UPS poller', function () {
		$base_path = apcupsd_test_intropage_root();

		$GLOBALS['__test_exec_background'] = [];

		apcupsd_poller_bottom();

		$GLOBALS['config']['base_path'] = $base_path;

		expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(count(apcupsd_intropage_panels()));
		expect($GLOBALS['__test_exec_background'][0][1])->toContain('/plugins/apcupsd/poller_apcupsd.php');
	});

	it('withdraws every panel and forgets the hash on uninstall', function () {
		apcupsd_intropage_unregister();

		expect($GLOBALS['__test_intropage']['unregistered_plugin'])->toBe(['apcupsd']);

		$deletes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'DELETE FROM settings') !== false;
		});

		expect(array_values($deletes)[0]['params'])->toBe(['apcupsd_intropage_sync']);
	});
});

describe('panel alarms', function () {
	it('maps card severities to Intropage alarm colours', function () {
		expect(apcupsd_intropage_alarm('down'))->toBe('red');
		expect(apcupsd_intropage_alarm('crit'))->toBe('red');
		expect(apcupsd_intropage_alarm('error'))->toBe('red');
		expect(apcupsd_intropage_alarm('recovering'))->toBe('yellow');
		expect(apcupsd_intropage_alarm('warn'))->toBe('yellow');
		expect(apcupsd_intropage_alarm('up'))->toBe('green');
		expect(apcupsd_intropage_alarm('ok'))->toBe('green');
		expect(apcupsd_intropage_alarm(''))->toBe('grey');
		expect(apcupsd_intropage_alarm('unknown'))->toBe('grey');
	});

	it('takes the worst of several severities', function () {
		expect(apcupsd_intropage_worst_state(['up', 'recovering', '']))->toBe('recovering');
		expect(apcupsd_intropage_worst_state(['down', 'up']))->toBe('down');
		expect(apcupsd_intropage_worst_state(['', '']))->toBe('');
	});

	it('derives each card\'s severity from the fleet aggregates', function () {
		$GLOBALS['apcupsd_dashboard_allowed_sql'] = '';

		$state = function (string $key, int $site, array $row): string {
			apcupsd_test_reset_db_mocks();
			apcupsd_test_mock_db('db_fetch_row_prepared', 'COUNT(*) AS total', $row);

			return apcupsd_intropage_card_state($key, [$site]);
		};

		expect($state('status', 9301, ['total' => 0]))->toBe('');
		expect($state('status', 9302, ['total' => 2, 'enabled' => 2, 'online' => 1, 'onbatt' => 0]))->toBe('recovering');
		expect($state('upses', 9303, ['total' => 1, 'enabled' => 0, 'online' => 0, 'onbatt' => 0]))->toBe('');
		expect($state('power', 9304, ['total' => 1, 'estCount' => 0]))->toBe('');
		expect($state('power', 9305, ['total' => 1, 'estCount' => 1, 'estWatts' => 950, 'estCapacity' => 1000]))->toBe('down');
		expect($state('gauges', 9306, ['total' => 1, 'enabled' => 0]))->toBe('');
		// Without RRD history the readings fall back to the latest-polled averages.
		expect($state('readings', 9307, ['total' => 1, 'enabled' => 1, 'avgLoad' => 50, 'avgCharge' => 50, 'avgTime' => 30]))->toBe('recovering');
	});
});

describe('panel size', function () {
	it('links the scoped panel stylesheet from the Cacti URL path with a version cache-buster', function () {
		$url_path = $GLOBALS['config']['url_path'];

		$GLOBALS['config']['url_path'] = '/monitor/';

		$link = apcupsd_intropage_css_link();

		$GLOBALS['config']['url_path'] = $url_path;

		expect($link)->toBe("<link rel='stylesheet' href='/monitor/plugins/apcupsd/css/intropage.css?v=" . plugin_apcupsd_version()['version'] . "'>");
		expect(is_file(__DIR__ . '/../../css/intropage.css'))->toBeTrue();
	});

	it('keeps HTML within the limit and replaces larger HTML with a notice', function () {
		expect(apcupsd_intropage_fit('<p>ok</p>', 3))->toBe('<p>ok</p>');

		$notice = apcupsd_intropage_fit(str_repeat('x', 60001), 1234);

		expect(strlen($notice))->toBeLessThan(1000);
		expect($notice)->toContain('There are too many UPSes (1,234) to list here.');
		expect($notice)->toContain('href="/cacti/plugins/apcupsd/apcupsd.php?action=dashboard"');
	});
});

describe('panel row budget', function () {
	it('falls back to five rows without Intropage\'s line count', function () {
		// A worker that has already loaded the Intropage stub cannot undefine it.
		$probe = <<<'PHP'
			require $argv[1];
			echo apcupsd_intropage_lines(['height' => 'triple'], 7);
			PHP;

		$process = proc_open([PHP_BINARY, '-r', $probe, '--', dirname(__DIR__, 2) . '/includes/intropage.php'], [1 => ['pipe', 'w']], $pipes);
		expect($process)->toBeResource();

		$output = stream_get_contents($pipes[1]);
		fclose($pipes[1]);

		expect(proc_close($process))->toBe(0)
			->and($output)->toBe('5');
	});

	it('sizes the budget like Intropage\'s panels for each height', function () {
		apcupsd_test_define_panel_lines();

		$GLOBALS['__test_panel_lines'] = [8 => 4];

		expect(apcupsd_intropage_lines([], 7))->toBe(5);
		expect(apcupsd_intropage_lines(['height' => 'normal'], 7))->toBe(5);
		expect(apcupsd_intropage_lines(['height' => 'double'], 7))->toBe(10);
		expect(apcupsd_intropage_lines(['height' => 'triple'], 8))->toBe(12);

		unset($GLOBALS['__test_panel_lines']);
	});

	it('fits items to the budget, keeping a row for the +N more line', function () {
		expect(apcupsd_fleet_fit(6, 2, 1, 0))->toBe(6);
		expect(apcupsd_fleet_fit(6, 2, 1, 5))->toBe(6);
		expect(apcupsd_fleet_fit(6, 2, 1, 2))->toBe(2);
		expect(apcupsd_fleet_fit(3, 2, 3, 5))->toBe(2);
		expect(apcupsd_fleet_fit(12, 1, 1, 5, 1))->toBe(3);
		expect(apcupsd_fleet_fit(12, 1, 1, 2, 1))->toBe(1);
		expect(apcupsd_fleet_more(0))->toBe('');
	});

	it('cuts the UPSes table to a normal panel, dropping the total row first, while the dashboard keeps every row', function () {
		$GLOBALS['apcupsd_dashboard_allowed_sql'] = '';

		$rows = [];

		for ($i = 1; $i <= 12; $i++) {
			$rows[] = ['id' => $i, 'name' => 'UPS ' . $i, 'host_id' => $i, 'enabled' => 'on', 'last_updated' => '', 'ups_status' => 'ONLINE', 'ups_load_percent' => 20, 'ups_battery_charge' => 100, 'ups_timeleft' => 30, 'ups_nominal_power' => 1000];
		}

		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'ORDER BY ups.name', $rows);
		apcupsd_test_mock_db('db_fetch_row_prepared', 'COUNT(*) AS total', ['total' => 12, 'enabled' => 12, 'online' => 12, 'onbatt' => 0, 'estCount' => 12, 'estWatts' => 2400, 'estCapacity' => 12000]);

		$seen = [];

		apcupsd_test_mock_db('db_fetch_assoc_prepared', function ($sql) use (&$seen) {
			if (strpos($sql, 'ORDER BY ups.name') === false) {
				return false;
			}

			$seen[] = $sql;

			return true;
		}, $rows);

		$panel = apcupsd_fleet_card_body('upses', [9601], 5);

		// Only the UPSes shown are fetched.
		expect($seen[0])->toEndWith('ORDER BY ups.name LIMIT 3');

		// Header + three UPSes + "+9 more" = five rows.
		expect(substr_count($panel, '<tr'))->toBe(4);
		expect($panel)->not->toContain('apcupsdDashTotalRow');
		expect($panel)->toContain('<p class="apcupsdFleetMore"><a href="apcupsd.php?action=dashboard">+9 more</a></p>');

		$dashboard = apcupsd_fleet_card_body('upses', [9601]);

		expect($seen[1])->toEndWith('ORDER BY ups.name');

		expect(substr_count($dashboard, '<tr'))->toBe(14);
		expect($dashboard)->toContain('apcupsdDashTotalRow');
		expect($dashboard)->not->toContain('apcupsdFleetMore');

		// A budget the UPSes fit without the total row drops just the total row.
		$rows = array_slice($rows, 0, 4);
		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'ORDER BY ups.name', $rows);
		apcupsd_test_mock_db('db_fetch_row_prepared', 'COUNT(*) AS total', ['total' => 4, 'enabled' => 4, 'online' => 4, 'onbatt' => 0, 'estCount' => 4, 'estWatts' => 800, 'estCapacity' => 4000]);

		$panel = apcupsd_fleet_card_body('upses', [9602], 5);

		expect(substr_count($panel, '<tr'))->toBe(5);
		expect($panel)->not->toContain('apcupsdDashTotalRow');
		expect($panel)->not->toContain('apcupsdFleetMore');
	});

	it('cuts tiles, bullets and gauges and drops captions under a small budget', function () {
		$GLOBALS['apcupsd_dashboard_allowed_sql'] = '';

		apcupsd_test_mock_db('db_fetch_row_prepared', 'COUNT(*) AS total', ['total' => 3, 'enabled' => 3, 'disabled' => 0, 'online' => 2, 'onbatt' => 1, 'avgLoad' => 40, 'avgCharge' => 90, 'avgTime' => 30, 'estCount' => 3, 'estWatts' => 600, 'estCapacity' => 3000]);

		expect(apcupsd_fleet_card_body('overview', [9701], 2))->toContain('+4 more');
		expect(apcupsd_fleet_card_body('overview', [9701], 5))->not->toContain('apcupsdFleetMore');
		expect(apcupsd_fleet_card_body('readings', [9702], 2))->toContain('+2 more');
		expect(apcupsd_fleet_card_body('gauges', [9703], 5))->toContain('+1 more');
		expect(substr_count(apcupsd_fleet_card_body('gauges', [9703], 5), 'apcupsdGaugeCell"'))->toBe(2);
		expect(apcupsd_fleet_card_body('status', [9704], 2))->not->toContain('apcupsdStackLegend');
		expect(apcupsd_fleet_card_body('status', [9704], 5))->toContain('apcupsdStackLegend');
		expect(apcupsd_fleet_card_body('power', [9705], 4))->not->toContain('apcupsdDashNote');
		expect(apcupsd_fleet_card_body('power', [9705]))->toContain('apcupsdDashNote');
	});
});

describe('panel update', function () {
	beforeEach(function () {
		apcupsd_test_define_panel_lines();

		$this->base_path = apcupsd_test_intropage_root();

		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_realms', function ($sql, $params) {
			return $params[1] === 'apcupsd.php' ? 2 : 1;
		});
	});

	afterEach(function () {
		$GLOBALS['config']['base_path'] = $this->base_path;
	});

	it('shows a notice for an unknown panel and denies a user when the realm is missing', function () {
		apcupsd_intropage_update(['id' => 14, 'panel_id' => 'apcupsd_fleet_retired'], 7);

		apcupsd_test_reset_db_mocks();
		apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_realms', 0);

		apcupsd_intropage_update(['id' => 15, 'panel_id' => 'apcupsd_fleet_status'], 7);

		[$unknown, $denied] = $GLOBALS['__test_intropage']['saved'];

		expect($unknown['panel']['data'])->toContain('Unknown panel.');
		expect($unknown['panel']['alarm'])->toBe('grey');
		expect($denied['panel']['data'])->toContain('You do not have permission to view the UPS Dashboards.');
	});

	it('accepts the site variable as a numeric_list array or a comma-separated string', function () {
		$GLOBALS['__test_realms'] = [102 => true, 101 => true];
		$seen                     = [];

		apcupsd_test_mock_db('db_fetch_row_prepared', function ($sql, $params) use (&$seen) {
			if (strpos($sql, 'COUNT(*) AS total') === false) {
				return false;
			}

			$seen[] = [$sql, $params];

			return true;
		}, ['total' => 1, 'enabled' => 1, 'disabled' => 0, 'online' => 1, 'onbatt' => 0]);

		apcupsd_intropage_update(['id' => 17, 'panel_id' => 'apcupsd_fleet_status', 'vars' => ['site' => [9502, 0, 9501]]], 7);
		apcupsd_intropage_update(['id' => 18, 'panel_id' => 'apcupsd_fleet_status', 'vars' => ['site' => '9504,0,9503']], 7);

		expect($seen[0][0])->toContain('(ups.site_id IN (?, ?) OR (ups.site_id = 0');
		expect($seen[0][1])->toBe([9501, 9502]);
		expect($seen[1][0])->toContain('(ups.site_id IN (?, ?) OR (ups.site_id = 0');
		expect($seen[1][1])->toBe([9503, 9504]);
	});

	it('renders fleet-wide for the poller user and restores the caller\'s scope', function () {
		$GLOBALS['apcupsd_dashboard_allowed_sql'] = '1=0';
		$seen                                     = [];

		apcupsd_test_mock_db('db_fetch_row_prepared', function ($sql, $params) use (&$seen) {
			if (strpos($sql, 'COUNT(*) AS total') === false) {
				return false;
			}

			$seen[] = $sql;

			return true;
		}, ['total' => 1, 'enabled' => 1, 'disabled' => 0, 'online' => 1, 'onbatt' => 0]);

		$result = apcupsd_intropage_update(['id' => 16, 'panel_id' => 'apcupsd_fleet_status', 'vars' => ['site' => '9401']], 0);

		expect($seen[0])->not->toContain('1=0');
		expect($result['alarm'])->toBe('green');
		expect($GLOBALS['apcupsd_dashboard_allowed_sql'])->toBe('1=0');
	});

	it('shows a user without the dashboard realm a notice, checking that user rather than the session', function () {
		$GLOBALS['__test_realms']      = [102 => true];
		$GLOBALS['__test_user_realms'] = [7 => [102 => false]];

		apcupsd_intropage_update(['id' => 11, 'panel_id' => 'apcupsd_fleet_overview'], 7);

		unset($GLOBALS['__test_user_realms']);

		$saved = $GLOBALS['__test_intropage']['saved'][0];

		expect($saved['user_id'])->toBe(7);
		expect($saved['panel']['alarm'])->toBe('grey');
		expect($saved['panel']['data'])->toContain('You do not have permission to view the UPS Dashboards.');
	});

	it('hands both unfiltered and Site-filtered renders to save_panel_result(), leaving persistence to Intropage', function () {
		$GLOBALS['__test_realms']          = [102 => true, 101 => false];
		$GLOBALS['__test_allowed_devices'] = [77];

		apcupsd_test_mock_db('db_fetch_assoc', 'SELECT DISTINCT host_id', [['host_id' => '77']]);
		apcupsd_test_mock_db('db_fetch_row_prepared', 'COUNT(*) AS total', ['total' => 1, 'enabled' => 1, 'disabled' => 0, 'online' => 1, 'onbatt' => 0]);

		$unfiltered = apcupsd_intropage_update(['id' => 19, 'panel_id' => 'apcupsd_fleet_status'], 7);

		expect($GLOBALS['__test_intropage']['saved'])->toHaveCount(1);
		expect($GLOBALS['__test_intropage']['saved'][0])->toBe(['panel' => $unfiltered, 'user_id' => 7]);
		expect($unfiltered['alarm'])->toBe('green');

		$filtered = apcupsd_intropage_update(['id' => 19, 'panel_id' => 'apcupsd_fleet_status', 'transient' => true, 'vars' => ['site' => [9801]]], 7);

		expect($GLOBALS['__test_intropage']['saved'])->toHaveCount(2);
		expect($GLOBALS['__test_intropage']['saved'][1])->toBe(['panel' => $filtered, 'user_id' => 7]);
		expect($filtered['transient'])->toBeTrue();
		expect($filtered['data'])->toContain('apcupsdStackBar');
	});

	it('renders the card body for the panel user\'s devices and Sites', function () {
		$GLOBALS['__test_realms']          = [102 => true, 101 => false];
		$GLOBALS['__test_allowed_devices'] = [5];
		$seen                              = [];

		apcupsd_test_mock_db('db_fetch_assoc', 'SELECT DISTINCT host_id', [['host_id' => '5'], ['host_id' => '6']]);
		apcupsd_test_mock_db('db_fetch_row_prepared', function ($sql, $params) use (&$seen) {
			if (strpos($sql, 'COUNT(*) AS total') === false) {
				return false;
			}

			$seen[] = [$sql, $params];

			return true;
		}, ['total' => 3, 'enabled' => 3, 'disabled' => 0, 'online' => 2, 'onbatt' => 1]);

		$saved = ['panel' => apcupsd_intropage_update(['id' => 12, 'panel_id' => 'apcupsd_fleet_overview', 'vars' => ['site' => [9101, 9102]]], 7)];

		expect($seen[0][0])->toContain('ups.site_id IN (?, ?) AND ups.host_id IN (5)');
		expect($seen[0][1])->toBe([9101, 9102]);
		expect($saved['panel']['alarm'])->toBe('red');
		expect($saved['panel']['data'])->toContain('apcupsdFleetTiles');
		expect($saved['panel']['data'])->not->toContain('ccCardHeader');
		expect(substr_count($saved['panel']['data'], '<link'))->toBe(1);
		expect($saved['panel']['data'])->toStartWith(apcupsd_intropage_css_link());
		expect($GLOBALS)->not->toHaveKey('apcupsd_dashboard_allowed_sql');
	});

	it('falls back to a notice when the UPSes table is too large for a panel', function () {
		$GLOBALS['__test_realms'] = [102 => true, 101 => true];

		$rows = [];

		for ($i = 1; $i <= 400; $i++) {
			$rows[] = ['id' => $i, 'name' => str_repeat('UPS ', 20) . $i, 'host_id' => $i, 'enabled' => 'on', 'last_updated' => '2026-01-01 00:00:00', 'ups_status' => 'ONLINE', 'ups_load_percent' => 20, 'ups_battery_charge' => 100, 'ups_timeleft' => 30, 'ups_nominal_power' => 0];
		}

		apcupsd_test_mock_db('db_fetch_assoc_prepared', 'ORDER BY ups.name', $rows);
		apcupsd_test_mock_db('db_fetch_row_prepared', 'COUNT(*) AS total', ['total' => 400, 'enabled' => 400, 'disabled' => 0, 'online' => 400, 'onbatt' => 0]);

		// A tall enough panel would list every UPS, which is too large to store.
		$GLOBALS['__test_panel_lines'] = [8 => 200];

		$saved = ['panel' => apcupsd_intropage_update(['id' => 13, 'panel_id' => 'apcupsd_fleet_upses', 'height' => 'triple', 'vars' => ['site' => '9201']], 8)];

		unset($GLOBALS['__test_panel_lines']);

		expect(strlen($saved['panel']['data']))->toBeLessThan(60000);
		expect($saved['panel']['data'])->toContain('There are too many UPSes (400) to list here.');
		expect(substr_count($saved['panel']['data'], '<link'))->toBeLessThanOrEqual(1);
		expect($saved['panel']['alarm'])->toBe('green');
	});
});
