/*
 * Copyright (C) 2004-2026 The Cacti Group
 * Licensed under the GNU General Public License, version 2 or later.
 *
 * Run against a disposable Cacti installation. The account needs access to
 * at least one UPS. Use a fleet interval and no per-UPS refresh.
 */
'use strict';

const assert = require('node:assert/strict');
const {chromium} = require('playwright');

async function checkNavigation(page) {
	const grid = page.locator('#apcupsd_dashboard');
	const picker = page.locator('#apcupsd_dashboard_refresh');
	const fleet = 'plugins/apcupsd/apcupsd.php?action=dashboard';

	await page.goto('index.php');
	await page.locator('#login_username').fill(process.env.CACTI_E2E_USERNAME);
	await page.locator('#login_password').fill(process.env.CACTI_E2E_PASSWORD);
	await page.locator('#login_password').press('Enter');
	await page.locator('#login_username').waitFor({state: 'detached'});

	await page.clock.install();
	await page.goto(fleet);
	await grid.waitFor();
	const seconds = Number(await picker.inputValue());
	assert.ok(seconds > 0, 'enable refresh on the fleet dashboard first');
	await page.waitForFunction(ms => window.refreshIsLogout === false && window.refreshMSeconds === ms, seconds * 1000);

	const link = grid.locator('a.apcupsdDashGlyph').first();
	const destination = new URL(await link.getAttribute('href'), page.url());
	assert.equal(destination.origin, new URL(page.url()).origin);
	const id = destination.searchParams.get('id');
	assert.match(id, /^[1-9]\d*$/);
	await link.click();
	const detail = page.locator('#apcupsd_dashboard[data-ups="' + id + '"]');
	await detail.waitFor();
	assert.equal(await picker.inputValue(), '0', 'use an account with individual UPS refresh off');

	await page.waitForFunction(() => window.refreshIsLogout === true);
	const timeout = await page.evaluate(() => window.refreshMSeconds);
	const elapsed = seconds * 1000 + 1000;
	assert.ok(timeout > elapsed, 'session must outlast the fleet refresh interval');

	const requests = [];
	page.on('request', request => {
		const url = new URL(request.url());
		if (url.pathname.endsWith('/apcupsd.php') && url.searchParams.get('action') === 'dashboard') {
			requests.push(url.href);
		}
	});

	await page.clock.fastForward(elapsed);
	assert.deepEqual(requests, [], 'the old fleet timer must never reload the fleet');
	assert.ok(await detail.isVisible(), 'the selected UPS stays visible after the fleet interval');

	await Promise.all([
		page.waitForURL(url => url.pathname.endsWith('/logout.php') && url.searchParams.get('action') === 'timeout'),
		page.clock.fastForward(timeout - elapsed + 1000)
	]);
}

async function main() {
	for (const name of ['CACTI_E2E_URL', 'CACTI_E2E_USERNAME', 'CACTI_E2E_PASSWORD']) {
		assert.ok(process.env[name], 'Missing ' + name);
	}

	const browser = await chromium.launch({channel: process.env.CACTI_E2E_BROWSER_CHANNEL});

	try {
		const page = await browser.newPage({baseURL: process.env.CACTI_E2E_URL});
		page.setDefaultTimeout(15000);
		await checkNavigation(page);
		console.log('UPS navigation and session timeout passed');
	} finally {
		await browser.close();
	}
}

main().catch(error => {
	console.error(error);
	process.exitCode = 1;
});
