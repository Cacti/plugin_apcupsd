# ChangeLog

Documentation update (unreleased): Refresh README release/source compatibility,
installation guidance and source-checked behavior.

--- 1.4.1 ---

* issue: Leaving the UPS or Fleet Dashboard with Refresh set no longer lets Cacti's page timer load the dashboard over another page (for example while the API or Graphs tab is shown); once the dashboard leaves the screen the timer is put back to Cacti's default
* feature: Add a UPS top tab holding the Fleet and UPS Dashboards, guarded by a new "View UPS Dashboards" realm that is granted on upgrade to every user and group already allowed to manage UPSes; UPSes are opened from the Fleet Dashboard's UPSes card and managed from Console > Management > UPSes, and old `upses.php?action=view`/`dashboard` links redirect to the tab
* feature: Add a Site dropdown to the Fleet Dashboard that scopes every card to the UPSes of one Site (or those without a Site) and is remembered per user
* issue: On Cacti 1.2.32 and later, the graph check and Run Graph Automation coordinate through Cacti's process registry instead of GET_LOCK(), so graph creation stays exclusive on a database cluster where named locks are granted per node; on Cacti 1.2.29 to 1.2.31 the registry is used once the processes table has been converted to InnoDB as the README describes, and otherwise the named lock is kept; a holder releases only the registry row it won, by its id (Cacti/plugin_syslog#502)
* dev: Sync css/card-widgets.css with the Cacti core Card API stylesheet (Cacti/cacti#9322, Cacti/cacti#9323): add the donut, progress ring, box plot, column chart, multi-line and waffle widgets, a stat change indicator, severity colours for the distribution and mini bars, and a shared series palette
* dev: Sync css/card-widgets.css with the Cacti core Card API stylesheet (Cacti/cacti#9088, Cacti/cacti#9095): add the card_sparkline() trend line styles
* dev: Sync js/cards.js with the Cacti core Card API controller (Cacti/cacti#8928): defer a card refresh until an in-flight grow or shrink settles so it no longer reverts the resize, target drops by row start so a taller card no longer captures a drop in a later row and a dragged card alone in its row no longer jumps up a row, and bind the add-card control once so a re-initialised grid receives added cards
* feature: Check UPS devices for missing graphs once a day, and on demand with `poller_apcupsd.php --graphs`, creating only graphs whose data sources return valid data
* issue: Re-render the Fleet and UPS Dashboards through `loadPageNoHeader` when the UPS, Timespan or Refresh dropdown changes instead of doing a full page refresh
* issue: Show the battery charge setting descriptions with one percent sign instead of %%: use %% instead of %%% in the translatable text, mark it as plain text for xgettext


--- 1.4.0 ---

* dev: Run the CI poller with the shared runner group so RRD files and structured directories pass permission verification
* security: Add a version-safe CSP nonce (`plugin_apcupsd_csp_nonce()`) to every inline `<script>`
* security: Replace all inline javascript handlers with jQuery assigned handlers
* issue: Provide better logging when UPSes are having communication issues with the Cacti data collector
* issue: Save the Poller ID chosen on the UPS form it was previously displayed, but never saved
* issue: Store the start time, manufacture date, master update, last on battery and last self test of `apcupsd_ups_stats` as unknown (NULL) when the UPS does not report them
* issue: If an SNMP device goes down, once it returns to service the UPS status is missed
* feature: Add a "Run Graph Automation" action to the UPSes list bulk-action dropdown
* feature: introduce Fleet Dashboard for UPSes
* feature: Properly refresh pages periodically using Cacti native API's
* feature: Update the UPS and Fleet dashboard graph timespan in place instead of reloading the whole page
* feature: Switch from using apcaccess to a native sockets based tcp poller for apcupsd targets
* feature: Allow Enable and Disable from the UPSes UI
* feature: Estimate each UPS's power draw as nominal power x load % for UPSes that do not report real wattage
* feature: Add a per-UPS Timeout (seconds) setting, 5 by default and limited to 1-120
* feature: Add support for monitoring UPSes through Network UPS Tools (NUT)
* feature: Support NUT TLS using self-signed certificates
* issue#66: Ignore non-finite RRD samples and power estimates in dashboard aggregates

--- 1.3.1 ---

* issue#10 Fix Display Version function
* issue#8: Edit/delete UPS issue
* issue#9: Error: Unknown column 'ups_dipsw' in 'INSERT INTO'
* issue: If there has been no LASTSTEST, errors appear in the Cacti Log
* feature#2: Provide Site and Location filters when viewing UPS's

--- 1.2 ---

* issue: Fix issue with replication full sync errors
* issue: A new UPS was not being polled due to a SQL error
* feature: Provide more output when running poller_apcupsd.php --debug

--- 1.1 ---

* feature#3: When changing UPS snmp and other settings on the UPS edit page, transfer those changes to the Cacti device
* feature: Support the 'ONLINE SLAVE' status as being a good status
* feature: Add the unknown column MASTER or ups_master to the stats table
* issue#5: Initial table creation failed due to bogus defaults
* issue#6: Typo field name ups_abmtemp should be ups_ambtemp
* issue: Unable to locate apcaccess command path
* issue: Fix some minor GUI display issues
* issue: Dont run automation until you have some information in the stats table

--- 1.0 ---

* Initial Release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
