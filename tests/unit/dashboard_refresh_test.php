<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The UPS and Fleet dashboards arm auto-refresh from their ready function by
 * setting Cacti's page refresh globals (apcupsdDashSetPageRefresh()), never
 * through set_page_refresh(): that stores the refresh in the session, and the
 * cards' RRD reads close the session before Cacti's footer can consume it, so
 * the next page (for example the UPS Dashboard opened from the Fleet Dashboard)
 * was sent back to the dashboard. The adapter re-renders the page through
 * loadPageNoHeader to apply a changed interval after persisting it through the
 * CSRF-protected refresh endpoint.
 */

require_once __DIR__ . '/../../includes/dashboard.php';

describe('dashboard auto-refresh', function () {
	$read = function (string $relative): string {
		$contents = file_get_contents(__DIR__ . '/../../' . $relative);

		expect($contents)->not->toBeFalse("Unable to read {$relative}");

		return (string) $contents;
	};

	it('hands the refresh to the page instead of storing it in the session', function () use ($read) {
		$source = $read('includes/dashboard.php');

		expect($source)->not->toContain('set_page_refresh([');
		expect(substr_count($source, ' data-refresh-seconds="\' . $current_refresh . \'"\''))->toBe(2);
		expect(substr_count($source, ' data-refresh-page="\' . html_escape($refresh_page) . \'"\''))->toBe(2);
	});

	it('arms the timer from both the Fleet and the per-UPS dashboard', function () use ($read) {
		$source = $read('includes/dashboard.php');

		expect($source)->toContain("\$refresh_page    = \$config['url_path'] . 'plugins/apcupsd/apcupsd.php?action=dashboard&site=' . \$site_param . '&header=false';");
		expect($source)->toContain("\$refresh_page    = \$config['url_path'] . 'plugins/apcupsd/apcupsd.php?action=view&id=' . \$ups_id . '&header=false';");
	});

	it('re-renders through loadPageNoHeader to apply a changed Refresh interval after persisting it', function () use ($read) {
		$js = $read('js/apcupsd_dashboard.js');

		$start = strpos($js, "document.getElementById('apcupsd_dashboard_refresh')");
		$end   = strpos($js, "document.getElementById('apcupsd_dashboard_refresh_now')");

		expect($start)->toBeGreaterThan(0);
		expect($end)->toBeGreaterThan($start);

		$handler = substr($js, (int) $start, (int) $end - (int) $start);

		expect($handler)->toContain('action: cfg.refreshAction, refresh: this.value');
		expect($handler)->toContain('apcupsdDashLoad(cfg.reload);');
	});

	it('re-renders the dashboards in place instead of a full page navigation when a dropdown changes', function () use ($read) {
		$js = $read('js/apcupsd_dashboard.js');

		expect($js)->not->toContain('window.location');
		expect($js)->toContain("loadPageNoHeader(url + sep + 'header=false', false, true);");
		expect($js)->toContain("apcupsdDashLoad('apcupsd.php?action=view&id=' + encodeURIComponent(this.value));");
		expect($js)->toContain("apcupsdDashLoad('apcupsd.php?action=dashboard&site=' + encodeURIComponent(param));");
		expect($js)->toContain("apcupsdDashLoad(reload + sep + 'predefined_timespan=' + encodeURIComponent(this.value));");
	});

	it('arms the refresh from the dashboard\'s ready function without a lingering observer', function () use ($read) {
		$js    = $read('js/apcupsd_dashboard.js');
		$start = strpos($js, 'function initApcupsdDashboard() {');
		$ready = substr($js, (int) $start, (int) strpos($js, 'function catalogue()', (int) $start) - (int) $start);

		expect($start)->toBeGreaterThan(0);
		expect($ready)->toContain('$(function() {');
		expect($ready)->toContain('apcupsdDashSetPageRefresh(grid);');
		expect($js)->not->toContain('MutationObserver');
		expect($js)->not->toContain('setInterval');
	});

	it('sets Cacti\'s page refresh globals and leaves the footer\'s timer alone with Refresh off', function () {
		$node = trim((string) shell_exec('command -v node 2>/dev/null'));

		if ($node === '') {
			$this->markTestSkipped('Node.js is not installed');
		}

		exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/../js/page_refresh.cjs') . ' 2>&1', $output, $status);

		expect($status)->toBe(0, implode("\n", $output));
	});

	it('persists only an interval the refresh picker offers, through a CSRF-checked POST', function () use ($read) {
		$source = $read('includes/dashboard.php');

		expect($source)->toContain('function apcupsd_dashboard_refresh_save(): string {');
		expect($source)->toContain("set_user_setting('apcupsd_dashboard_refresh', (int) \$posted);");
		expect($source)->toContain('!csrf_check(false)');
	});

	it('clears a leftover session refresh before the cards\' RRD reads close the session', function () use ($read) {
		$source = $read('includes/dashboard.php');

		expect(substr_count($source, 'apcupsd_dashboard_clear_session_refresh();'))->toBe(2);

		$offset = 0;

		for ($i = 0; $i < 2; $i++) {
			$clear = strpos($source, 'apcupsd_dashboard_clear_session_refresh();', $offset);
			$cards = strpos($source, "foreach (\$layout['order'] as \$key) {", (int) $clear);

			expect($clear)->toBeGreaterThan(0);
			expect($cards)->toBeGreaterThan($clear);

			$offset = (int) $clear + 1;
		}
	});
});

describe('apcupsd_dashboard_clear_session_refresh()', function () {
	afterEach(function () {
		unset($_SESSION['refresh']);
	});

	it('drops a dashboard refresh an earlier release left in the session', function () {
		$_SESSION['refresh'] = ['seconds' => 30, 'page' => '/cacti/plugins/apcupsd/apcupsd.php?action=dashboard&site=-1&header=false', 'logout' => 'false'];

		apcupsd_dashboard_clear_session_refresh();

		expect(isset($_SESSION['refresh']))->toBeFalse();
	});

	it('keeps a refresh another page set', function () {
		$_SESSION['refresh'] = ['seconds' => 60, 'page' => '/cacti/graph_view.php?header=false', 'logout' => 'false'];

		apcupsd_dashboard_clear_session_refresh();

		expect($_SESSION['refresh']['page'])->toBe('/cacti/graph_view.php?header=false');
	});
});
