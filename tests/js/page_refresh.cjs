/*
 * Checks apcupsdDashSetPageRefresh() in js/apcupsd_dashboard.js: a dashboard's
 * ready function sets Cacti's page refresh globals from the grid and re-arms
 * setupPageTimeout(), and leaves the footer's timer alone when Refresh is off.
 * Exits non-zero on failure.
 */
'use strict';

const path   = require('path');
const assert = require('assert');

const FOOTER = {page: '/cacti/logout.php?action=timeout', ms: 1440000, logout: true};

global.window = global;

// The grid is passed through $(); attr() returns undefined for a missing attribute, like jQuery.
global.$ = (el) => ({attr: (name) => (name in el.attrs ? el.attrs[name] : undefined)});

const setRefresh = require(path.join(__dirname, '..', '..', 'js/apcupsd_dashboard.js')).apcupsdDashSetPageRefresh;

assert.strictEqual(typeof setRefresh, 'function', 'apcupsdDashSetPageRefresh exported');

function grid(attrs) {
	return {attrs: attrs};
}

function scenario(name, attrs, opts, check) {
	const state = {armed: 0};

	// What the footer (include/global_session.php) set for this page.
	global.refreshIsLogout = FOOTER.logout;
	global.refreshPage     = FOOTER.page;
	global.refreshMSeconds = FOOTER.ms;

	if (opts.refreshFunction !== undefined) {
		global.refreshFunction = opts.refreshFunction;
	} else {
		delete global.refreshFunction;
	}

	global.setupPageTimeout = function() { state.armed++; };

	setRefresh(grid(attrs));
	check(state, name);
}

const UPS   = '/cacti/plugins/apcupsd/apcupsd.php?action=view&id=1&header=false';
const FLEET = '/cacti/plugins/apcupsd/apcupsd.php?action=dashboard&site=-1&header=false';

scenario('UPS Dashboard with Refresh set', {'data-refresh-seconds': '60', 'data-refresh-page': UPS}, {}, (s, name) => {
	assert.strictEqual(global.refreshPage, UPS, name);
	assert.strictEqual(global.refreshMSeconds, 60000, name);
	assert.strictEqual(global.refreshIsLogout, false, name);
	assert.strictEqual(s.armed, 1, name);
	assert.strictEqual('refreshFunction' in global, false, name + ': refreshFunction left undeclared on 1.2.x');
});

scenario('Fleet Dashboard on Cacti 1.3 clears refreshFunction', {'data-refresh-seconds': '30', 'data-refresh-page': FLEET}, {refreshFunction: 'refreshGraphs()'}, (s, name) => {
	assert.strictEqual(global.refreshPage, FLEET, name);
	assert.strictEqual(global.refreshMSeconds, 30000, name);
	assert.strictEqual(global.refreshFunction, '', name);
	assert.strictEqual(s.armed, 1, name);
});

[
	['Refresh off', {'data-refresh-seconds': '0', 'data-refresh-page': UPS}],
	['no interval', {'data-refresh-page': UPS}],
	['no page', {'data-refresh-seconds': '60'}],
	['bad interval', {'data-refresh-seconds': 'abc', 'data-refresh-page': UPS}]
].forEach(([name, attrs]) => {
	scenario(name, attrs, {}, (s) => {
		assert.strictEqual(global.refreshPage, FOOTER.page, name);
		assert.strictEqual(global.refreshMSeconds, FOOTER.ms, name);
		assert.strictEqual(global.refreshIsLogout, FOOTER.logout, name);
		assert.strictEqual(s.armed, 0, name);
	});
});

console.log('page refresh: 6 scenarios passed');
