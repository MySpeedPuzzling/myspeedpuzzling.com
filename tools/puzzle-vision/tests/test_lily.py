"""The lily profile and the container settings (runbook image-pipeline.md §7a)."""

import httpx

from puzzle_vision import analyzers as A
from puzzle_vision import config, profiles
from puzzle_vision.api import InternalApi
from puzzle_vision.lock import cgroup_free_percent


def test_the_lily_profile_embeds_only_the_whole_picture_at_the_macs_version():
    lily = profiles.load("lily")
    assert set(lily.analyzers) == {"embed_siglip2_full"} and A.REQUIRES["embed_siglip2_full"] == ()
    assert lily.version("embed_siglip2_full") == profiles.load("m3-solo").version("embed_siglip2_full")
    assert [p.stages for p in lily.phases] == [("embed_siglip2_full",)] and lily.daily_phases == ("embed",)
    assert not lily.derive_after_daily and not lily.propose_crops_daily and not lily.finished_photo
    s = lily.analyzers["embed_siglip2_full"]
    assert s.claim_limit <= 50 and 60 <= s.lease_seconds() <= 600, "few claims, short leases - lily never sits on work"


def test_a_container_has_a_fixed_worker_name(monkeypatch):
    monkeypatch.setenv(config.WORKER_HOST_ENV, "lily")
    assert config.worker_id("lily") == "lily-lily"
    monkeypatch.delenv(config.WORKER_HOST_ENV)
    assert config.worker_id("lily", hostname="m3.local") == "m3-lily"


def test_inside_the_box_the_public_host_is_forwarded_and_the_token_comes_from_the_env_only(monkeypatch):
    monkeypatch.setenv(config.BASE_URL_ENV, "http://msp-web:8080")
    monkeypatch.setenv(config.FORWARDED_HOST_ENV, "myspeedpuzzling.com")
    assert config.default_base_url() == "http://msp-web:8080"
    assert config.token_provider_for(config.default_base_url()) is config.env_token_only
    seen = {}

    def handler(request: httpx.Request) -> httpx.Response:
        seen.update(request.headers)
        return httpx.Response(200, json={"current": None})

    InternalApi("http://msp-web:8080", lambda: "t", transport=httpx.MockTransport(handler), min_interval=0).current_difficulty_model()
    assert seen["host"] == "myspeedpuzzling.com" and seen["x-forwarded-proto"] == "https" and seen["x-forwarded-host"] == "myspeedpuzzling.com"
    monkeypatch.delenv(config.FORWARDED_HOST_ENV)
    monkeypatch.delenv(config.BASE_URL_ENV)
    assert config.forwarded_headers() == {} and config.default_base_url() == config.DEFAULT_BASE_URL


def test_container_memory_counts_without_the_reclaimable_file_cache(tmp_path):
    (tmp_path / "memory.max").write_text("8589934592\n")
    (tmp_path / "memory.current").write_text(str(6 * 2**30))
    (tmp_path / "memory.stat").write_text(f"anon 123\ninactive_file {4 * 2**30}\nactive_file 1\n")
    assert cgroup_free_percent(tmp_path) == 75  # 2 GiB of 8 used
    (tmp_path / "memory.max").write_text("max\n")
    assert cgroup_free_percent(tmp_path) is None
    assert cgroup_free_percent(tmp_path / "missing") is None
