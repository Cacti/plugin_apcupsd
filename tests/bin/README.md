# Measuring fleet history

Run this optional benchmark on a disposable Cacti 1.2.x installation with
local RRDtool, a working database and the default 5-minute data source
profile with AVERAGE, MIN and MAX archives. From the Cacti root, run

```sh
for size in 10 100 1000; do
    UPS_BENCH_HOSTS=$size php plugins/apcupsd/tests/bin/benchmark-fleet.php
done
```

Each process measures one fleet load metric over two five-minute samples.
The first call starts with empty application caches. The second uses the
same request cache. Neither call clears the operating system's file cache.
The command checks the result against alternating 20% and 80% loads and
reports elapsed time, session SELECTs, RRDtool fetches and process peak PHP memory.
The count includes Cacti's profile and path lookups. Debug logging to a
private file adds some overhead. The benchmark uses temporary tables and
removes its own archives when it finishes.
