# E12 lab scripts

What `../../10-gap-experiments.md` E12 measured. Data (never committed: player and puzzle ids) goes to a folder given as `LAB`:

1. `bin/worktree run php -d memory_limit=3600M bin/console myspeedpuzzling:evaluate-predictions --fit-before=<cut> --repeats-csv=…/repeats-<cut>.csv`, the same with `--first-tries-csv=…/first-tries-<cut>.csv`
2. `solves.csv` (`../e10/solves.sql`) and `activity.csv` (`activity.sql`: every result a player took part in)
3. `c12c.py <cut>` (adds the breaks), then any of: `a12.py`, `a12b.py [--v12]` (question A), `b12.py` + `b12b.py` (the own record), `o12.py` (is the own miss real), `c12d.py`, `c12x.py` (the two breaks), `m12.py` (centre terms), `d12.py` (drift, feedback, guards)
4. `v12.py <cut>`: the candidate as one thing

**Frozen before the holdout was opened** (chosen on the cut 2026-09-01, looked at once more on 2026-06-01; the cut 2026-03-01 tested on 03-01..06-01 is run once, after this commit):
own miss = half-life 10 results, kappa 5, clip 0.4, earlier days and recorded before; weights apart for gaps under / from 60 days;
far = ln(1 + max(days since any result - 7, 0) / 30); width record = half-life 50 (kappa 20) and of the size 20 (kappa 10);
return = far of the last 30+ day break × 0.5^((results since - 1) / 3); factor clipped 0.6-1.8; first tries never narrower than today
when under 5 players solved the puzzle or its difficulty is 1.25+; no cap at an earlier time; no centre term on first tries.

The PHP version against the lab, from the worktree's root (`LAB` = the folder with the CSVs of `evaluate-predictions`, which hold player ids and
are never committed): `LAB=… php -d memory_limit=3600M php_run.php <cut> - [tag]` fits and applies `OwnRecordFitter` on them,
`php_score.py <cut> [tag]` scores it, `php_pair.py` compares two tags on the same rows,
`php_guard.py <LAB> <tag A> <tag B> <cut>…` two tags against their base by kind of break (what the rule "a break = nothing solved nor recorded" was decided on).
