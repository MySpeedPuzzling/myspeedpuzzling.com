# puzzle-vision on lily (runbook docs/features/insights/image-pipeline.md "lily"): the `lily` profile - SigLIP 2 on the
# whole picture of new / changed puzzles (torch fp32 on the CPU) - and `derive --quick-fallback`. One-shot jobs from
# cron (lily.srv apps/msp-vision); no port, no web service. Non-root, read-only root file system: writable are /data
# (work state, image cache, the kept fit - PUZZLE_VISION_HOME) and /tmp. The model is NOT in the image: it comes from
# the `msp-vision_hf` volume (HF_HOME), filled once, and the hub stays offline at runtime.
#   docker build -t msp-vision tools/puzzle-vision
FROM python:3.12.16-slim@sha256:191083cdf6c7bda8c76158983163ead5d5cf7b77cf3033e805bb0f5296f51b4b

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    PUZZLE_VISION_HOME=/data \
    PUZZLE_VISION_PROFILE=lily \
    PUZZLE_VISION_HOST=lily \
    PUZZLE_VISION_TORCH_THREADS=4 \
    OMP_NUM_THREADS=4 \
    MKL_NUM_THREADS=4 \
    # numpy's OpenBLAS (pthreads) sizes itself by the host's 16 cores, not the container's 4-CPU quota: measured 10×
    # slower ridge fits (a test: 57 s vs 6 s) - pin it to the quota
    OPENBLAS_NUM_THREADS=4 \
    HF_HOME=/hf \
    HF_HUB_OFFLINE=1 \
    TRANSFORMERS_OFFLINE=1 \
    MALLOC_ARENA_MAX=2 \
    PYTHONPATH=/app

WORKDIR /app

# libgl/libglib: opencv-python-headless needs neither; libgomp1 for torch's OpenMP
RUN apt-get update \
    && apt-get install -y --no-install-recommends libgomp1 \
    && rm -rf /var/lib/apt/lists/*

RUN pip install --no-cache-dir --root-user-action=ignore --index-url https://download.pytorch.org/whl/cpu torch==2.14.1
COPY docker/requirements-cpu.txt ./
RUN pip install --no-cache-dir --root-user-action=ignore -r requirements-cpu.txt

# The light dependency set straight from pyproject.toml; the code itself runs from /app (profiles/ next to it, the
# stage processes start as `python -m puzzle_vision.cli`), not as an installed package
COPY pyproject.toml ./
RUN python -c "import tomllib; print('\n'.join(tomllib.load(open('pyproject.toml', 'rb'))['project']['dependencies']))" > requirements-light.txt \
    && pip install --no-cache-dir --root-user-action=ignore -r requirements-light.txt
COPY puzzle_vision ./puzzle_vision
COPY profiles ./profiles
RUN groupadd --system --gid 10001 vision \
    && useradd --system --uid 10001 --gid vision --no-create-home --shell /usr/sbin/nologin vision \
    && mkdir -p /data /hf && chown vision:vision /data /hf

USER 10001:10001
ENTRYPOINT ["python", "-m", "puzzle_vision.cli"]
CMD ["--help"]
