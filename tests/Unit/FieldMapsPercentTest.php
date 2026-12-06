<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

it('shows one percent sign in the battery charge descriptions', function () {
	require __DIR__ . '/../../includes/field_maps.php';

	// Cacti's __uf() turns %% into % for text without placeholders
	expect(str_replace('%%', '%', $ups_database['MBATTCHG']['description']))->toBe('Min battery charge % (BCHARGE) required for system shutdown');
	expect(str_replace('%%', '%', $ups_database['RETPCT']['description']))->toBe('Battery charge % required after power off to restore power');
});
