# E14 scripts

Candidate v13 with **every** fit made before the cut (`../../10-gap-experiments.md` E14). The data holds player and puzzle ids: it goes to a folder
given as `LAB` and is never committed. From the worktree's root:

1. `bin/worktree run php -d memory_limit=3600M bin/console myspeedpuzzling:evaluate-predictions --fit-before=<cut> --repeats-csv=$LAB/repeats-<cut>.csv`
   (v7 - v11 fitted before the cut)
2. `solves.csv`: every boxed, not suspicious solo solve with seconds - `player_id, puzzle_id, solved, tracked, seconds`, the moments as epoch seconds, ordered
   by player, solved, tracked, id. `activity.csv`: `../e12/activity.sql`
3. `LAB=… php -d memory_limit=3500M php_run.php <cut>` fits v12 (`OwnRecordFitter`) and v13 (`UsualChangeFitter`) before the cut and writes `v13-<cut>.csv`
4. `LAB=… python php_score.py <cut> <end>`: v13 against v12 on the repeats from the cut to the end, 95 % intervals over players
