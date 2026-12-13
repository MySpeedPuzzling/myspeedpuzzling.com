"""Quick estimates of new / changed pictures (`derive --quick-fallback`, runbook image-pipeline.md "lily").

The nightly derive (difficulty_prior.run, the Macs) estimates every puzzle it has a picture vector for. A picture that
arrives during the day waits for the next night, so the next player's time prediction for it falls back to the brand ×
size guess. lily embeds the whole picture within minutes (profile `lily`, `embed_siglip2_full`) and this module turns
that vector into an estimate of the **fallback model** `ridge-siglip2-full` - the only model the whole-picture vector
can feed - for the puzzles that have **no estimate of their current picture** at all.

Two steps, never one forked copy of the nightly logic:
- **fit** (at most every REFIT_HOURS, never in the backup window QUIET_UTC unless there is no fit at all): the
  fallback model exactly as the nightly derive fits it - the same reads, `build_corpus`, training rows,
  `difficulty_prior.fit_and_guard` (train, validate, the paired guard with this machine's kept holdout model, the
  guard against the model's current record). A run either guard refuses keeps NO fit: nothing is pushed until a later
  fit passes. A passing fit is kept in the state directory (QUICK_FIT_FILE, with every training row's picture
  fingerprint) and its newer-from-older model becomes the next fit's paired baseline. **Nothing is recorded**: the
  model record stays the nightly run's (an append-only record is the Macs' guard baseline; a fit that pushes a handful
  of estimates is no model run of its own), so the quick estimates carry the record's own model + version.
- **apply** (every run): `GET …/puzzle-difficulty-estimates/missing` (label + the current picture's analyses inline),
  a small corpus of those puzzles through the same `build_corpus`, only vectors of the analyzer versions the fit was
  trained on, then `difficulty_prior.estimates_for` - the same out-of-fold and interval rules as the nightly push:
  a training row whose picture is unchanged gets its out-of-fold value and interval; a puzzle the fit trained on under
  ANOTHER picture gets the full model and `outOfFold: false` (its label was seen); any other labelled puzzle the full
  model (`outOfFold: true`), an unlabelled one `outOfFold: false`. Pushed with `onlyIfMissing` - the server keeps an
  estimate of the same picture that arrived meanwhile (`already_estimated`), so a quick estimate never replaces the
  model of record's. The nightly run replaces every quick estimate with its own (the same model's, or the model of
  record's once the crop embeddings exist).
"""

from __future__ import annotations

import json
import logging
import os
import pickle
import time
from collections import Counter
from dataclasses import replace
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Any, Callable, Iterable

import numpy as np

from ..api import DifficultyLabel
from ..payload import as_map
from . import difficulty_prior as dp

log = logging.getLogger(__name__)

QUICK_FIT_FILE = "difficulty_prior-quick-fallback.pkl"
QUICK_REPORT_FILE = "difficulty_prior-quick-last-run.json"
QUICK_FIT_FORMAT = 1
REFIT_HOURS = 24.0
QUIET_UTC = (0, 4)  # lily's backup window (00:00-04:00 UTC): no bulk reads then, unless there is no fit at all
# what the fallback model reads: its vectors (whole picture, else the crop's), the crop facts of the interval model,
# the crop trust stored with the estimates - and nothing of the model of record (no DINOv2, no extras)
FIT_ANALYZERS = ("artwork", "embed_siglip2", "embed_siglip2_full", dp.CROP_TRUST)
VECTOR_ANALYZERS = ("embed_siglip2", "embed_siglip2_full")


def _now() -> datetime:
    return datetime.now(timezone.utc)


def fit_path(state_dir: Path | None) -> Path | None:
    return None if state_dir is None else Path(state_dir) / QUICK_FIT_FILE


def load_fit(state_dir: Path | None) -> dict[str, Any] | None:
    path = fit_path(state_dir)
    if path is None or not path.exists():
        return None
    try:
        with open(path, "rb") as f:
            data = pickle.load(f)  # our own file in the profile's state directory
    except (OSError, pickle.UnpicklingError, EOFError, AttributeError, ImportError, ValueError) as e:
        log.warning("[quick] the kept fit is unreadable (%s) - fitting again", e)
        return None
    ok = isinstance(data, dict) and data.get("format") == QUICK_FIT_FORMAT and data.get("model") == dp.FALLBACK_MODEL
    return data if ok and data.get("modelVersion") == dp.MODEL_VERSION else None


def _save_fit(state_dir: Path | None, data: dict[str, Any]) -> None:
    path = fit_path(state_dir)
    if path is None:
        return
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    with open(tmp, "wb") as f:
        pickle.dump(data, f, protocol=5)
    os.replace(tmp, path)


def _drop_fit(state_dir: Path | None) -> None:
    path = fit_path(state_dir)
    if path is not None:
        path.unlink(missing_ok=True)


def fit_age_hours(fit: dict[str, Any] | None, now: datetime) -> float | None:
    if not fit:
        return None
    at = datetime.strptime(str(fit["computedAt"]), "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)
    return (now - at) / timedelta(hours=1)


def needs_refit(fit: dict[str, Any] | None, now: datetime, refit_hours: float = REFIT_HOURS) -> bool:
    """No fit (or another format / model version) = fit now, whatever the hour; an old one only outside QUIET_UTC."""
    if fit is None:
        return True
    age = fit_age_hours(fit, now)
    return age is not None and age >= refit_hours and not (QUIET_UTC[0] <= now.hour < QUIET_UTC[1])


# fit ----------------------------------------------------------------------------------------------------------------
def fit(api: Any, state_dir: Path | None, now: Callable[[], datetime] = _now) -> dict[str, Any]:
    """The fallback model as the nightly derive fits it, through both push guards. Keeps the fit only when they pass."""
    started = time.monotonic()
    at = now().strftime("%Y-%m-%dT%H:%M:%SZ")
    labels = list(api.iter_difficulty_labels())
    meta = {i.puzzle_id: i for i in api.iter_images(status="all", limit=1000)}
    pictures = {p: (m.fingerprint, m.pieces_count) for p, m in meta.items()}
    brands = {p: str(as_map(getattr(m, "manufacturer", None)).get("id") or "") for p, m in meta.items()}

    def rows(a: str) -> Iterable[dict[str, Any]]:
        return api.iter_analyses(a, only_current=True, limit=1000) if a in FIT_ANALYZERS else []

    corpus = dp.build_corpus(labels, pictures, rows, {p: b for p, b in brands.items() if b})
    ids = sorted(corpus.puzzles)
    train_ids = [p for p in ids if corpus.puzzles[p].label is not None
                 and corpus.puzzles[p].label.index_count >= dp.MIN_TRAIN_INDICES and corpus.has_fallback(p)]  # type: ignore[union-attr]
    summary: dict[str, Any] = {"computedAt": at, "labels": len(labels), "puzzles": len(ids), "trainingSize": len(train_ids),
                               "inputVersions": dict(corpus.versions), "dropped": dict(corpus.dropped)}
    if len(train_ids) < dp.MIN_TRAINING:
        _drop_fit(state_dir)
        summary["skipped"] = f"only {len(train_ids)} training puzzles (the model needs {dp.MIN_TRAINING}) - no fit, nothing pushed"
        return summary
    g = dp.fit_and_guard(api, dp.FALLBACK_MODEL, corpus, train_ids, corpus.fallback_x, corpus.fallback_vectors, state_dir)
    summary |= {"holdoutSpearman": float(g.evaluation["holdoutSpearman"]), "previousHoldoutSpearman": g.previous_holdout,
                "previousModelVersion": (g.previous or {}).get("modelVersion"), "guardCompared": g.compared,
                "guardSkipped": g.skipped, "pairedGuard": {k: g.paired.get(k) for k in ("compared", "skipped", "regression")},
                "overall": g.evaluation.get("overall"), "seconds": round(time.monotonic() - started, 1)}
    if g.reasons:
        _drop_fit(state_dir)
        summary["blocked"] = ("; ".join(g.reasons) + " - the nightly derive's push guard would refuse this fit: no fit kept, "
                              "no quick estimate pushed until a later fit passes")
        log.error("[quick] %s", summary["blocked"])
        return summary
    if g.held is not None:
        dp.save_holdout(state_dir, dp.FALLBACK_MODEL, dp.MODEL_VERSION, g.held, at)
    fitted = g.fitted
    fitted.context = replace(fitted.context, neighbours=None)  # type: ignore[arg-type]  # training-row kNN: not needed to apply
    _save_fit(state_dir, {
        "format": QUICK_FIT_FORMAT, "model": dp.FALLBACK_MODEL, "modelVersion": dp.MODEL_VERSION, "computedAt": at,
        "fitted": fitted, "trainFingerprints": {p: corpus.puzzles[p].fingerprint for p in train_ids},
        "inputVersions": {a: corpus.versions[a] for a in VECTOR_ANALYZERS if a in corpus.versions},
        "dims": fitted.full.dims, "summary": summary,
    })
    log.info("[quick] fallback fit kept: %d training puzzles, holdout Spearman %.3f (%.0f s)", len(train_ids),
             summary["holdoutSpearman"], summary["seconds"])
    return summary


# apply --------------------------------------------------------------------------------------------------------------
def missing_corpus(items: list[dict[str, Any]], versions: dict[str, str]) -> dp.Corpus:
    """The puzzles of the missing list as a corpus - through the nightly `build_corpus`; vectors only of the analyzer
    versions the fit was trained on (another version's vector is another model's: left out, counted)."""
    pictures = {i["puzzleId"]: (i.get("imageFingerprint"), i.get("piecesCount")) for i in items}
    labels = [DifficultyLabel.from_api(i["label"]) for i in items if isinstance(i.get("label"), dict)]
    brands = {i["puzzleId"]: str(i["manufacturerId"]) for i in items if i.get("manufacturerId")}
    by_analyzer: dict[str, list[dict[str, Any]]] = {}
    other_version: Counter = Counter()
    for i in items:
        for a, row in as_map(i.get("analyses")).items():
            if not isinstance(row, dict):
                continue
            if a in VECTOR_ANALYZERS and row.get("analyzerVersion") != versions.get(a):
                other_version[a] += 1
                continue
            by_analyzer.setdefault(a, []).append(row)
    corpus = dp.build_corpus(labels, pictures, lambda a: by_analyzer.get(a, []), brands)
    for a, n in other_version.items():
        corpus.dropped[f"{a}NotTheFitsVersion"] += n
    return corpus


def apply(api: Any, fit_data: dict[str, Any], now: Callable[[], datetime] = _now, dry_run: bool = False,
          items: list[dict[str, Any]] | None = None) -> dict[str, Any]:
    """Estimates of the puzzles without an estimate of their current picture, pushed only-if-missing."""
    at = now().strftime("%Y-%m-%dT%H:%M:%SZ")
    fitted: dp.Fitted = fit_data["fitted"]
    if items is None:
        items = list(api.iter_missing_estimates(analyses=FIT_ANALYZERS))
    summary: dict[str, Any] = {"missing": len(items), "fitComputedAt": fit_data["computedAt"]}
    if not items:
        return summary | {"estimates": 0}
    corpus = missing_corpus(items, fit_data["inputVersions"])
    dims = fit_data["dims"]
    domain = [p for p in sorted(corpus.puzzles) if corpus.has_fallback(p)]
    domain = [p for p in domain if [corpus.fallback_x([p]).X.shape[1], 0, 0, 0] == list(dims)]
    summary |= {"withVector": len(domain), "dropped": dict(corpus.dropped)}
    if not domain:
        return summary | {"estimates": 0}

    # training rows of the fit whose picture is unchanged keep their out-of-fold value; a training row under another
    # picture is none of them - and its label was seen by the full model
    train_fp: dict[str, str] = fit_data["trainFingerprints"]
    keep = np.array([corpus.puzzles.get(p) is not None and corpus.puzzles[p].fingerprint == train_fp.get(p) for p in fitted.train_ids], dtype=bool)
    view = replace(fitted, train_ids=[p for p, k in zip(fitted.train_ids, keep) if k], oof=fitted.oof[keep],
                   oof_bounds=fitted.oof_bounds[keep], oof_sizes=np.asarray(fitted.oof_sizes)[keep])
    seen = {p for p in fitted.train_ids if p in corpus.puzzles and corpus.puzzles[p].fingerprint != train_fp.get(p)}
    factors, _ = dp.picture_factors(dp.load_picture_factor_basis(), corpus, domain)
    estimates, non_finite = dp.estimates_for(view, corpus, domain, corpus.fallback_x, at, corpus.fallback_vectors,
                                             dp.MODEL_VERSION, factors, seen=seen, training_size=len(fitted.train_ids))
    summary |= {"estimates": len(estimates), "outOfFold": sum(e.out_of_fold for e in estimates), "nonFinite": non_finite,
                "trainedUnderAnotherPicture": len(seen & set(domain))}
    if dry_run:
        return summary | {"dryRun": "nothing pushed"}
    counts: Counter = Counter()
    for o in api.store_difficulty_estimates(estimates, only_if_missing=True):
        counts[o.status] += 1
        if o.status == "invalid":
            log.warning("[quick] estimate refused as invalid for %s: %s", o.puzzle_id, o.errors or o.message)
    summary["pushed"] = {k: counts.get(k, 0) for k in ("stored", "already_estimated", "stale_fingerprint", "hidden", "unknown_puzzle", "invalid")}
    return summary


def run(api: Any, state_dir: Path | None, *, refit_hours: float = REFIT_HOURS, dry_run: bool = False,
        now: Callable[[], datetime] = _now) -> dict[str, Any]:
    """One quick run: refit when due (and the guards pass), then estimate what is missing. Writes QUICK_REPORT_FILE."""
    started = time.monotonic()
    if not api.endpoint_exists(dp.LABELS_PATH):
        raise dp.NotAvailableYet("difficulty_prior's endpoints are not deployed - nothing computed or pushed")
    summary: dict[str, Any] = {"model": dp.FALLBACK_MODEL, "modelVersion": dp.MODEL_VERSION}
    fit_data = load_fit(state_dir)
    if needs_refit(fit_data, now(), refit_hours):
        summary["fit"] = fit(api, state_dir, now)
        fit_data = load_fit(state_dir)
    if fit_data is None:
        summary["skipped"] = "no fit the push guards let through - nothing pushed"
    else:
        summary["apply"] = apply(api, fit_data, now, dry_run=dry_run)
    summary["seconds"] = round(time.monotonic() - started, 1)
    if state_dir is not None:
        try:
            Path(state_dir).mkdir(parents=True, exist_ok=True)
            (Path(state_dir) / QUICK_REPORT_FILE).write_text(json.dumps(summary, indent=1, default=str))
        except OSError as e:
            log.warning("[quick] could not write the run report: %s", e)
    return summary
