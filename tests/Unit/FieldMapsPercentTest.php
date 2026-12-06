<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Cacti's __() turns %% into % when the text has no printf placeholder, so a
 * literal percent sign must be written %%. The battery charge descriptions
 * used %%%, which showed as %% on the page.
 */

it('describes the battery charge fields with a single percent sign', function () {
	require __DIR__ . '/../../includes/field_maps.php';

	// Same conversion as Cacti's __uf() for text without placeholders
	$shown = array_map(
		fn ($field) => str_replace('%%', '%', html_entity_decode($field['description'], ENT_QUOTES | ENT_HTML5, 'UTF-8')),
		$ups_database
	);

	expect($shown['MBATTCHG'])->toBe('Min battery charge % (BCHARGE) required for system shutdown');
	expect($shown['RETPCT'])->toBe('Battery charge % required after power off to restore power');

	foreach ($shown as $description) {
		expect($description)->not->toContain('%%');
	}
});
