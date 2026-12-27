# Checking dashboard navigation

Use a disposable Cacti installation with one linked UPS and working RRD history.
Show the UPSes card and Fleet Readings or Fleet Gauges. Give the test
account dashboard access, set Fleet Dashboard refresh to 5 seconds and
set the individual UPS refresh to **No Refresh**. The test signs in, opens
the UPS from its fleet row, advances the browser clock past the fleet
interval and checks that the session still reaches the normal logout page.

Use the Playwright dependency from a Cacti E2E checkout. Set
`CACTI_E2E_URL` to the installation URL ending in a slash and provide
`CACTI_E2E_USERNAME` and `CACTI_E2E_PASSWORD` through the environment.
From the plugin root, with `CACTI_ROOT` pointing at that checkout, run

```sh
NODE_PATH="$CACTI_ROOT/tests/e2e/node_modules" CACTI_E2E_BROWSER_CHANNEL=chrome node tests/js/dashboard_navigation.cjs
```

Omit the channel to use Playwright's Chromium. The test ends its own
session. It leaves both refresh preferences unchanged.
