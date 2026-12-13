"""derive --quick-fallback (derive/quick_fallback.py, runbook image-pipeline.md "lily"): the fallback model's estimates
of puzzles without one of their current picture - the same fit, guards, out-of-fold and interval rules as the nightly
run, never replacing an estimate of the same picture."""

from datetime import datetime, timezone

import pytest

from puzzle_vision.derive import difficulty_prior as dp
from puzzle_vision.derive import quick_fallback as qf
from puzzle_vision.payload import vector_to_b64

from .conftest import pid
from .test_difficulty_prior import NOW, planted, put, unit

FULL = "embed_siglip2_full"
LATER = lambda: datetime(2026, 10, 19, 9, 0, tzinfo=timezone.utc)  # noqa: E731


def test_the_quick_estimates_are_the_nightly_fallback_estimates(api, server, tmp_path):
    planted(server, labelled=575, full_only=range(560, 590))  # 560-574 labelled: training rows, out of fold
    nightly = dp.run(api, now=NOW, report_dir=tmp_path / "mac")
    assert nightly[dp.FALLBACK_MODEL].get("recorded")
    fallback = {p: e for p, e in server.estimates.items() if e["model"] == dp.FALLBACK_MODEL}
    assert len(fallback) == 30
    main = {p: dict(e) for p, e in server.estimates.items() if e["model"] == dp.MODEL}
    for p in fallback:  # the pictures arrived after the night: nothing estimated yet
        del server.estimates[p]
    records = len(server.models)

    summary = qf.run(api, tmp_path / "lily", now=NOW)

    assert summary["fit"]["trainingSize"] == nightly[dp.FALLBACK_MODEL]["trainingSize"]
    assert summary["apply"]["missing"] == 30 and summary["apply"]["pushed"]["stored"] == 30
    assert len(server.models) == records, "the quick path records no model run"
    for p, e in fallback.items():
        q = server.estimates[p]
        for k in ("model", "modelVersion", "logDifficulty", "logP10", "logP25", "logP75", "logP90", "outOfFold", "trainingSize", "imageFingerprint"):
            assert q[k] == e[k], (p, k)
    assert {p: e for p, e in server.estimates.items() if e["model"] == dp.MODEL} == main, "the model of record's estimates untouched"
    assert any(e["outOfFold"] for e in fallback.values()) and not all(e["outOfFold"] for e in fallback.values())

    again = qf.run(api, tmp_path / "lily", now=LATER)
    assert "fit" not in again, "the kept fit is reused within REFIT_HOURS"
    assert again["apply"]["missing"] == 0


def test_never_replaces_an_estimate_of_the_same_picture(api, server, tmp_path):
    planted(server, full_only=range(560, 590))
    qf.fit(api, tmp_path, now=NOW)
    items = list(api.iter_missing_estimates(analyses=qf.FIT_ANALYZERS))
    assert len(items) == 600
    # the nightly push lands between the listing and the quick push
    raced = pid(570)
    server.estimates[raced] = {"puzzleId": raced, "model": dp.MODEL, "modelVersion": "1.3.0", "imageFingerprint": server.puzzles[raced]["imageFingerprint"]}

    summary = qf.apply(api, qf.load_fit(tmp_path), now=NOW, items=items)

    assert summary["pushed"]["already_estimated"] == 1
    assert server.estimates[raced]["model"] == dp.MODEL
    assert all(e["model"] == dp.FALLBACK_MODEL for p, e in server.estimates.items() if p != raced)


def test_a_training_row_under_another_picture_is_not_out_of_fold(api, server, tmp_path):
    planted(server, full_only=range(560, 590))
    qf.fit(api, tmp_path, now=NOW)
    fit_data = qf.load_fit(tmp_path)
    trained = pid(3)
    assert trained in fit_data["trainFingerprints"] and server.labels[trained]["indexCount"] >= 3
    # a new picture: a new fingerprint, embedded on lily; the label follows the puzzle
    server.puzzles[trained]["imageFingerprint"] = "feedfacefeedface"
    for a in ("artwork", "embed_siglip2", "embed_dinov2"):
        server.analyses.pop((a, trained), None)
    put(server, FULL, trained, {"dim": 24, "vector": vector_to_b64(unit(__import__("numpy").ones(24)))})
    same = pid(5)  # a training row whose picture did not change keeps its out-of-fold value
    server.estimates = {p: e for p, e in server.estimates.items() if p == "nothing"}

    summary = qf.apply(api, fit_data, now=NOW)

    assert summary["trainedUnderAnotherPicture"] == 1
    assert server.estimates[trained]["outOfFold"] is False, "its label was in the full model's training"
    assert server.estimates[trained]["imageFingerprint"] == "feedfacefeedface"
    i = fit_data["fitted"].train_ids.index(same)
    assert server.estimates[same]["outOfFold"] is True
    assert server.estimates[same]["logDifficulty"] == round(float(dp._clip(fit_data["fitted"].oof[i])), 5)


def test_a_vector_of_another_version_is_left_out(api, server, tmp_path):
    planted(server, full_only=range(560, 590))
    qf.fit(api, tmp_path, now=NOW)
    server.estimates = {}
    new = server.add_puzzle(700)
    put(server, FULL, new, {"dim": 24, "vector": vector_to_b64(unit(__import__("numpy").ones(24)))}, version="2.0.0+other")

    summary = qf.apply(api, qf.load_fit(tmp_path), now=NOW)

    assert new not in server.estimates
    assert summary["dropped"].get(f"{FULL}NotTheFitsVersion") == 1


def test_a_fit_the_guards_refuse_pushes_nothing(api, server, tmp_path, monkeypatch):
    planted(server, full_only=range(560, 590))
    real = dp.fit_and_guard

    def refusing(*args, **kwargs):
        g = real(*args, **kwargs)
        g.reasons.append("paired holdout Spearman 0.5000 vs the stored model's 0.7000 (more than 0.02 lower)")
        return g

    monkeypatch.setattr(dp, "fit_and_guard", refusing)
    summary = qf.run(api, tmp_path, now=NOW)

    assert "blocked" in summary["fit"] and "skipped" in summary and "apply" not in summary
    assert server.estimates == {} and qf.load_fit(tmp_path) is None
    assert not (tmp_path / dp.HOLDOUT_FILE.format(model=dp.FALLBACK_MODEL)).exists(), "a refused fit is no paired baseline"


def test_too_few_training_puzzles_fit_nothing(api, server, tmp_path):
    planted(server, n=100, labelled=50)
    summary = qf.run(api, tmp_path, now=NOW)
    assert "skipped" in summary["fit"] and server.estimates == {}


@pytest.mark.parametrize(("age_hours", "hour", "expected"), [
    (None, 2, True),     # no fit: fit now, even in the backup window
    (1.0, 12, False),
    (25.0, 12, True),
    (25.0, 2, False),    # an old fit waits for the end of the backup window
])
def test_refit_rules(age_hours, hour, expected):
    now = datetime(2026, 12, 13, hour, 0, tzinfo=timezone.utc)
    fit = None if age_hours is None else {"computedAt": (now - __import__("datetime").timedelta(hours=age_hours)).strftime("%Y-%m-%dT%H:%M:%SZ")}
    assert qf.needs_refit(fit, now) is expected
