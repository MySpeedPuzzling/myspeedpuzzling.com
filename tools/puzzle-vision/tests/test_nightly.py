"""The daily run around the pictures (nightly.py), the runner's bookkeeping of stages stopped for memory, the proxy's 404."""

from __future__ import annotations

import json
import subprocess
import sys

import httpx
import pytest

from puzzle_vision import cli, profiles
from puzzle_vision.api import InternalApi, NotFound
from puzzle_vision.lock import top_processes
from puzzle_vision.nightly import MAX_RESUMES, NightlyRun
from puzzle_vision.runner import EXIT_DEADLINE, EXIT_STOPPED, Runner, RunOptions
from puzzle_vision.workstate import WorkState


class Night:
    """A NightlyRun with scripted picture passes: each entry = (exit code, stages stopped for memory)."""

    def __init__(self, monkeypatch, tmp_path, passes, memory=lambda: 80, steps=None, hours=6.0, profile="m3-solo", max_images=None):
        monkeypatch.setenv("PUZZLE_VISION_HOME", str(tmp_path))
        ctx = cli.Context(cli.parser().parse_args(["run", "--profile", profile, "--daily"]))
        self.events: list[str] = []
        self.hours: list[float | None] = []
        self.now = 1_000_000.0
        script = iter(passes)
        night = self

        class FakeRunner:
            def __init__(self, opts, api, workstate):
                night.hours.append(opts.hours)
                self.stored, self.crashed, self.interrupted = {"describe": 10}, [], []

            def run(self):
                night.events.append("pictures")
                rc, self.interrupted = next(script)
                return rc

        def step(name):
            return lambda: night.events.append(name)

        self.run = NightlyRun(RunOptions(profiles.load(profile), "https://msp.test", hours=hours, daily=True, max_images=max_images), ctx,
                              steps or [("finished_photos", step("photos")), ("derive", step("derive"))], cli.StopOnSignals,
                              memory=memory, clock=lambda: self.now, runner=FakeRunner)
        self.state_dir = ctx.settings.state_dir
        monkeypatch.setattr("puzzle_vision.status.report", lambda *a, **k: {"coverage": {"describe": {
            "total": 100, "done": 90, "remaining": 10, "stale": 1}}})

    def summary(self):
        return json.loads(next(self.state_dir.glob("last-run-*.json")).read_text())


def test_a_quiet_night_derives_once_and_leaves_a_summary(monkeypatch, tmp_path):
    n = Night(monkeypatch, tmp_path, [(0, [])])
    assert n.run.run() == 0 and n.events == ["pictures", "photos", "derive"]
    assert n.hours == [3.0]  # the last three of the six hours belong to the derive
    s = n.summary()
    assert s["exitCode"] == 0 and s["stored"] == {"describe": 10} and s["steps"] == {"finished_photos": "ok", "derive": "ok"}
    assert s["coverage"] == {"describe": {"total": 100, "done": 90, "remaining": 10}} and s["resumes"] == 0


@pytest.mark.parametrize("first", [(EXIT_DEADLINE, []), (0, ["describe"])], ids=["out of time", "stopped for memory"])
def test_unfinished_pictures_come_back_after_the_derive(monkeypatch, tmp_path, first):
    n = Night(monkeypatch, tmp_path, [first, (0, [])])
    assert n.run.run() == 0 and n.events == ["pictures", "photos", "derive", "pictures"]
    assert n.hours == [3.0, 6.0]  # the clock stands still here: everything up to the end of the window
    assert n.summary()["resumes"] == 1 and n.summary()["stored"] == {"describe": 20}


def test_a_stop_ends_the_night_without_derive_but_with_a_summary(monkeypatch, tmp_path):
    n = Night(monkeypatch, tmp_path, [(EXIT_STOPPED, [])])
    assert n.run.run() == EXIT_STOPPED and n.events == ["pictures"] and n.summary()["exitCode"] == EXIT_STOPPED


def test_a_stop_during_a_step_ends_the_night(monkeypatch, tmp_path):
    import os
    import signal

    def photos():
        with cli.StopOnSignals() as inner:  # as cmd_finished_photos does
            os.kill(os.getpid(), signal.SIGTERM)
            assert inner.wait(5)

    before = signal.getsignal(signal.SIGTERM)
    n = Night(monkeypatch, tmp_path, [(0, [])], steps=[("finished_photos", photos), ("derive", lambda: pytest.fail("no derive after a stop"))])
    assert n.run.run() == EXIT_STOPPED and signal.getsignal(signal.SIGTERM) is before


def test_a_crashed_step_does_not_take_the_next_one_with_it(monkeypatch, tmp_path):
    done = []

    def photos():
        raise RuntimeError("boom")

    n = Night(monkeypatch, tmp_path, [(0, [])], steps=[("finished_photos", photos), ("derive", lambda: done.append(1))])
    assert n.run.run() == 1 and done == [1]
    assert n.summary()["steps"] == {"finished_photos": "error: RuntimeError: boom", "derive": "ok"}


def test_the_second_go_waits_for_memory_and_gives_up_at_the_end_of_the_window(monkeypatch, tmp_path):
    monkeypatch.setattr("puzzle_vision.nightly.MEMORY_POLL_SECONDS", 0)
    n = Night(monkeypatch, tmp_path, [(0, ["describe"]), (0, [])])
    values = iter([30, 54, 55])
    n.run.memory = lambda: next(values)
    assert n.run.run() == 0 and n.events[-1] == "pictures" and next(values, None) is None

    n = Night(monkeypatch, tmp_path, [(0, ["describe"])])

    def short() -> int:
        n.now += 3600
        return 30

    n.run.memory = short
    assert n.run.run() == EXIT_DEADLINE and n.events == ["pictures", "photos", "derive"]


def test_the_number_of_goes_is_capped(monkeypatch, tmp_path):
    n = Night(monkeypatch, tmp_path, [(0, ["describe"])] * (MAX_RESUMES + 1))
    assert n.run.run() == EXIT_DEADLINE and n.events.count("pictures") == MAX_RESUMES + 1


def test_lilys_capped_run_is_one_pass(monkeypatch, tmp_path):
    n = Night(monkeypatch, tmp_path, [(EXIT_DEADLINE, ["embed_siglip2_full"])], hours=0.25, profile="lily", max_images=200, steps=[])
    n.run.steps = []
    assert n.run.run() == EXIT_DEADLINE and n.events == ["pictures"] and n.hours == [0.25]


def test_the_machines_hook_gets_the_summary_and_cannot_change_the_result(monkeypatch, tmp_path):
    n = Night(monkeypatch, tmp_path, [(0, [])])
    hook = n.state_dir / "after-run"
    hook.write_text(f'#!/bin/sh\ncp "$1" "{tmp_path}/seen.json"\nexit 7\n')
    hook.chmod(0o755)
    assert n.run.run() == 0 and json.loads((tmp_path / "seen.json").read_text())["exitCode"] == 0


def test_runner_notes_memory_stops_and_crashes(monkeypatch, api, tmp_path):
    r = Runner(RunOptions(profiles.load("m3-solo"), "https://msp.test", daily=True), api, WorkState(tmp_path / "w.sqlite"))
    ends = {"segmentation": ({"stored": 5, "memoryStop": True}, 3), "vision_labels": ({}, 1),
            "colors": ({"stored": 2, "memoryStop": True}, 3), "traits": ({"stored": 4, "memoryStop": False}, 0)}

    def spawn(analyzer, gate=False, env_extra=None):
        stats, rc = ends[analyzer]
        path = tmp_path / f"{analyzer}.json"
        path.write_text(json.dumps(stats))
        return subprocess.Popen([sys.executable, "-c", f"raise SystemExit({rc})"]), str(path)

    monkeypatch.setattr(r, "_spawn", spawn)
    assert r.run_phase(r.opts.profile.phase("features")) == 11
    assert r.interrupted == ["segmentation", "colors"] and r.crashed == ["vision_labels"]
    assert r.stored == {"segmentation": 5, "vision_labels": 0, "colors": 2, "traits": 4}


def test_a_stage_stopped_while_it_waits_for_memory_says_so(monkeypatch, api, server, tmp_path):
    """Memory under the watchdog's limit from the start: the stage never gets the lock - that is a memory stop too."""
    from puzzle_vision import lock, stages
    from puzzle_vision.download import Downloader

    from .test_worker import FakeStage

    monkeypatch.setenv("PUZZLE_VISION_HOME", str(tmp_path))
    stage = FakeStage()
    stage.needs_model_lock = True
    monkeypatch.setattr(stages, "create", lambda *a, **k: stage)
    monkeypatch.setattr(cli, "_probe", lambda *a: True)

    class Tripped(lock.MemoryWatchdog):
        def start(self):
            self.tripped = True

    def acquire(self, timeout=None, stop=None):
        stop.set()
        raise lock.LockTimeout("stopped while waiting for the model lock")

    monkeypatch.setattr(lock, "MemoryWatchdog", Tripped)
    monkeypatch.setattr(lock.ModelLock, "acquire", acquire)
    stats = tmp_path / "stats.json"
    args = cli.parser().parse_args(["stage-worker", "--profile", "m1-air", "--analyzer", "ocr", "--stats-file", str(stats)])
    ctx = cli.Context(args)
    ctx._api = api
    ctx._downloader = Downloader(tmp_path / "img", ctx.workstate, per_second=0, transport=httpx.MockTransport(server.handler))
    assert cli.cmd_stage_worker(args, ctx) == 3 and json.loads(stats.read_text())["memoryStop"] is True


def test_the_lock_is_never_waited_for_past_the_deadline():
    import time

    assert cli._lock_timeout(None) == cli.LOCK_TIMEOUT_SECONDS
    assert 90 < cli._lock_timeout(time.time() + 100) <= 100 and cli._lock_timeout(time.time() - 5) == 0


def _api(answers, sleeps, **kwargs):
    it = iter(answers)
    return InternalApi("https://msp.test", token_provider=lambda: "t", transport=httpx.MockTransport(lambda request: next(it)),
                       min_interval=0, sleep=sleeps.append, **kwargs)


def test_the_proxys_404_is_waited_out_and_the_apps_own_is_final():
    proxy = httpx.Response(404, text="404 page not found\n")
    sleeps: list[float] = []
    assert _api([proxy, proxy, httpx.Response(200, json={"puzzles": [], "nextCursor": None})], sleeps).list_images()["puzzles"] == []
    assert sleeps == [1.0, 2.0]

    sleeps = []
    with pytest.raises(NotFound):
        _api([httpx.Response(404, json={"error": "Puzzle not found"})], sleeps)._request("GET", "/internal-api/x")
    assert sleeps == []

    with pytest.raises(NotFound):
        _api([proxy] * 3, sleeps, max_retries=2)._request("GET", "/internal-api/x")
    assert sleeps == [1.0, 2.0]


def test_top_processes_names_the_biggest_first():
    out = " 1048576 /Applications/A.app/Contents/MacOS/A\n 5242880 /System/VM Service\n  12 sh\n"
    assert top_processes(2, run=lambda *a, **k: subprocess.CompletedProcess(a, 0, out)) == "VM Service 5.0 GB, A 1.0 GB"
