"""The daily run (`run --daily`): what happens around the runner's pass over the pictures.

1. the pictures, until `derive_reserve_hours` before the end of the `--hours` window;
2. finished photos, derive, crop proposals - also when the pictures ran out of time: a backlog of one slow stage must
   not cost the whole catalogue its fresh tags and estimates. A step that crashes does not take the next ones with it;
3. in what is left of the window, the pictures again when the memory watchdog stopped a stage or the time ran out - each
   go only once enough memory is free. Their derived results follow the next night.

SIGTERM / Ctrl-C ends all of it. However the run ends, a summary is written to `last-run-<profile>.json` and handed to
the machine's own hook (`after-run` in the state directory, when there is one) - e.g. to report it to somebody.
"""

from __future__ import annotations

import json
import logging
import os
import subprocess
import threading
import time
from dataclasses import replace
from datetime import datetime, timezone
from typing import Any, Callable

from .lock import RESUME_FREE_PERCENT, free_memory_percent
from .runner import EXIT_DEADLINE, EXIT_STOPPED, Runner, RunOptions

log = logging.getLogger(__name__)

EXIT_FAILED = 1
HOOK = "after-run"
HOOK_TIMEOUT_SECONDS = 300
MAX_RESUMES = 6  # each go loads the models again
MEMORY_POLL_SECONDS = 60.0
MIN_RESUME_SECONDS = 600.0  # less than this left: not worth loading a model


def _iso(t: float) -> str:
    return datetime.fromtimestamp(t, timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


class NightlyRun:
    def __init__(self, opts: RunOptions, ctx: Any, steps: list[tuple[str, Callable[[], Any]]], stop_on_signals: Callable[[], Any],
                 memory: Callable[[], int] = free_memory_percent, clock: Callable[[], float] = time.time,
                 runner: Callable[..., Runner] = Runner) -> None:
        self.opts = opts
        self.ctx = ctx
        self.steps = steps
        self.stop_on_signals = stop_on_signals
        self.memory = memory
        self.clock = clock
        self.runner = runner
        self.started = clock()
        self.window_end = self.started + opts.hours * 3600 if opts.hours else None
        self.stored: dict[str, int] = {}
        self.crashed: list[str] = []
        self.memory_stops: list[str] = []
        self.step_results: dict[str, str] = {}
        self.resumes = 0

    def run(self) -> int:
        rc = EXIT_FAILED
        try:
            rc = self._run()
            return rc
        finally:
            self._report(rc)

    # the night -------------------------------------------------------------------------------------------------------
    def _run(self) -> int:
        rc, unfinished = self._pictures(self._picture_hours())
        if rc == EXIT_STOPPED:
            return rc
        with self.stop_on_signals() as stop:
            for name, step in self.steps:
                self._step(name, step)
                if stop.is_set():
                    return EXIT_STOPPED
        if unfinished and self._may_resume():
            rc = self._resume()
        if rc == 0 and any(result.startswith("error") for result in self.step_results.values()):
            return EXIT_FAILED
        return rc

    def _picture_hours(self) -> float | None:
        hours = self.opts.hours
        reserve = self.ctx.profile.derive_reserve_hours
        return max(hours - reserve, hours / 2) if hours and reserve else hours

    def _pictures(self, hours: float | None) -> tuple[int, bool]:
        """One pass. Answers its exit code and whether pictures it could have done are left."""
        r = self.runner(replace(self.opts, hours=hours), self.ctx.api, self.ctx.workstate)
        rc = r.run()
        for analyzer, n in r.stored.items():
            self.stored[analyzer] = self.stored.get(analyzer, 0) + n
        self.crashed += [a for a in r.crashed if a not in self.crashed]
        self.memory_stops += r.interrupted
        return rc, rc == EXIT_DEADLINE or bool(r.interrupted)

    def _step(self, name: str, step: Callable[[], Any]) -> None:
        t = time.monotonic()
        try:
            code = step()
            self.step_results[name] = f"exit {code}" if code else "ok"
        except Exception as e:  # noqa: BLE001 - the other steps still run; the summary and the exit code say it failed
            log.exception("[nightly] %s failed", name)
            self.step_results[name] = f"error: {type(e).__name__}: {e}"
        log.info("[nightly] %s: %s, %.1f min", name, self.step_results[name], (time.monotonic() - t) / 60)

    # the rest of the window ------------------------------------------------------------------------------------------
    def _may_resume(self) -> bool:
        """Only for a night with a window and a derive (not lily's capped run, which cron repeats within minutes)."""
        return self.window_end is not None and self.ctx.profile.derive_after_daily and self.opts.max_images is None

    def _seconds_left(self) -> float:
        assert self.window_end is not None
        return self.window_end - self.clock()

    def _resume(self) -> int:
        while self.resumes < MAX_RESUMES:
            with self.stop_on_signals() as stop:
                free = self._wait_for_memory(stop)
                if stop.is_set():
                    return EXIT_STOPPED
            if free is None:
                break
            self.resumes += 1
            log.info("[nightly] back to the unfinished pictures (%d %% memory free, %.0f min left)", free, self._seconds_left() / 60)
            rc, unfinished = self._pictures(self._seconds_left() / 3600)
            if rc == EXIT_STOPPED or not unfinished:
                return rc
        log.info("[nightly] unfinished pictures stay for the next night")
        return EXIT_DEADLINE

    def _wait_for_memory(self, stop: threading.Event) -> int | None:
        """The free memory once it is enough, None when the window is over first."""
        while not stop.is_set() and self._seconds_left() >= MIN_RESUME_SECONDS:
            free = self.memory()
            if free >= RESUME_FREE_PERCENT:
                return free
            log.info("[nightly] only %d %% memory free (need %d %%) - waiting", free, RESUME_FREE_PERCENT)
            stop.wait(MEMORY_POLL_SECONDS)
        return None

    # the report ------------------------------------------------------------------------------------------------------
    def summary(self, rc: int) -> dict[str, Any]:
        out: dict[str, Any] = {
            "profile": self.opts.profile.name,
            "startedAt": _iso(self.started),
            "finishedAt": _iso(self.clock()),
            "exitCode": rc,
            "stored": self.stored,
            "memoryStops": self.memory_stops,
            "resumes": self.resumes,
            "crashedStages": self.crashed,
            "steps": self.step_results,
        }
        if rc != EXIT_STOPPED and self.ctx.profile.derive_after_daily:  # a stop must end within launchd's ExitTimeOut
            try:
                from .status import report

                coverage = report(self.ctx.api, self.opts.profile, self.ctx.workstate, all_analyzers=True)["coverage"]
                out["coverage"] = {a: {k: c[k] for k in ("total", "done", "remaining")} for a, c in coverage.items()}
            except Exception as e:  # noqa: BLE001 - the report goes out without it
                log.warning("[nightly] no coverage for the summary: %s", e)
        return out

    def _report(self, rc: int) -> None:
        """Never changes how the run ended."""
        try:
            state_dir = self.ctx.settings.state_dir
            path = state_dir / f"last-run-{self.opts.profile.name}.json"
            path.write_text(json.dumps(self.summary(rc), indent=2))
            hook = state_dir / HOOK
            if hook.is_file() and os.access(hook, os.X_OK):
                done = subprocess.run([str(hook), str(path)], timeout=HOOK_TIMEOUT_SECONDS, check=False)
                log.info("[nightly] %s answered %d", HOOK, done.returncode)
        except Exception:  # noqa: BLE001
            log.exception("[nightly] the summary or its hook failed")
