set -e
mkdir -p /root/ai-bench/hf && cp /root/ai-bench-bench.py /root/ai-bench/bench.py
echo "load before: $(cat /proc/loadavg)"
docker run --rm --name ai-bench --cpus=8 --cpu-shares=256 --memory=16g -v /root/ai-bench:/w -e HF_HOME=/w/hf -e HF_HUB_DISABLE_TELEMETRY=1 python:3.12-slim bash -c "pip install -q --no-cache-dir torch --index-url https://download.pytorch.org/whl/cpu >/dev/null 2>&1 && pip install -q --no-cache-dir transformers sentencepiece protobuf pillow numpy >/dev/null 2>&1 && python -c 'import torch;print(\"torch\",torch.__version__,torch.backends.quantized.engine)' && python /w/bench.py" 2>&1 | grep -v -i "warn\|deprecat\|quantiz.*api\|^ *[0-9]\. \|pt2e\|Loading weights"
echo "load after: $(cat /proc/loadavg)"
