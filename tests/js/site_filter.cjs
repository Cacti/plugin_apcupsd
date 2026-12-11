/*
 * Checks the Fleet Dashboard Site filter's All Sites rule and request value in
 * js/apcupsd_dashboard.js. Exits non-zero on failure.
 */
'use strict';

const path   = require('path');
const assert = require('assert');

const {apcupsdSiteSelection, apcupsdSiteParam} = require(path.join(__dirname, '..', '..', 'js', 'apcupsd_dashboard.js'));

// Picking All Sites clears every other option.
assert.deepStrictEqual(apcupsdSiteSelection(['-1', '0', '3'], '-1', true), ['-1']);

// Picking any other option clears All Sites.
assert.deepStrictEqual(apcupsdSiteSelection(['-1', '3'], '3', true), ['3']);
assert.deepStrictEqual(apcupsdSiteSelection(['0', '3'], '7', true), ['0', '3', '7']);

// Clearing the last option falls back to All Sites.
assert.deepStrictEqual(apcupsdSiteSelection([], '3', false), ['-1']);
assert.deepStrictEqual(apcupsdSiteSelection(['0'], '3', false), ['0']);

// The request value drops All Sites and falls back to -1.
assert.strictEqual(apcupsdSiteParam(['-1']), '-1');
assert.strictEqual(apcupsdSiteParam([]), '-1');
assert.strictEqual(apcupsdSiteParam(['0', 3, '7']), '0,3,7');

console.log('site filter: all checks passed');