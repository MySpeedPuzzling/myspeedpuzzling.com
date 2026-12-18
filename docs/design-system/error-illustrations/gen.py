"""Generate error-page illustration candidates with FLUX.2 Klein 4B on local ComfyUI (:8000)."""
import json, sys, time, urllib.request, pathlib

OUT = pathlib.Path(__file__).parent / "out"
OUT.mkdir(exist_ok=True)
URL = "http://127.0.0.1:8000"

STYLE = (
    "Semi-flat line illustration with soft color fills, modern SaaS app onboarding illustration style, clean SVG-like vector linework. "
    "Every shape has a consistent dark navy outline (#2b3445, about 2px) with rounded caps. Inside outlines soft pastel fills with very subtle gradients, "
    "never 3D, never isometric, no realistic shading. Palette: coral-salmon pink #EC726F as the main accent, sky blue #69b3fe, soft lavender purple #4e54c8, "
    "a touch of teal-aqua, white with a faint blue-gray tint for light areas. A few short horizontal navy dash marks and tiny dots as decoration. "
    "Light, friendly, slightly whimsical, not childish. One compact centered spot illustration on a pure plain white background, no frame, no border, "
    "no text, no letters, no numbers. "
    "Jigsaw pieces look exactly like the standard puzzle-piece icon: a rounded square with exactly one round knob on a narrow neck or one matching round socket per side, "
    "symmetric and centered, never wavy or blobby. Few large pieces only."
)

CONCEPTS = {
    "404a": "A nearly finished jigsaw puzzle seen straight from the front, lying flat, made of a few large pieces in coral, sky blue and lavender, with exactly ONE empty piece-shaped hole in the middle. A big magnifying glass with a navy handle hovers over the empty hole, searching for the missing piece.",
    "404b": "A small open puzzle box, tipped on its side and completely empty, next to a nearly finished jigsaw puzzle of a few large pieces with one empty piece-shaped hole. A small dotted navy path with a question mark curl wanders from the box. The missing piece is nowhere to be seen.",
    "500a": "A cute round stopwatch in coral and white that has broken: its spring pops out of the top like a jack-in-the-box, a small screw and gear fly off, the clock hands are bent. Two large jigsaw pieces lie next to it. Funny, light mishap mood, not dramatic.",
    "500b": "One large coral jigsaw piece cracked into two halves with a zig-zag crack, held together by a criss-cross of two light-blue sticky bandage plasters, and a small wrench lying beside it. A few tiny navy dash marks show it just snapped. Funny, light mishap mood.",
    "403a": "A large coral jigsaw piece trying to squeeze into a socket of a blue puzzle that clearly does not fit: the socket is far too small and a different shape. The puzzle area around the socket has a small navy padlock on it. Playful 'not allowed' mood.",
    "403b": "A closed puzzle box in sky blue and lavender wrapped with a coral ribbon and a big navy-outlined padlock on the front. One jigsaw piece leans against the box. Calm, friendly 'members only, not for you' mood.",
}


def graph(prompt, seed, prefix):
    return {
        "1": {"class_type": "UnetLoaderGGUF", "inputs": {"unet_name": "flux-2-klein-4b-Q8_0.gguf"}},
        "2": {"class_type": "CLIPLoader", "inputs": {"clip_name": "qwen_3_4b.safetensors", "type": "flux2", "device": "default"}},
        "3": {"class_type": "VAELoader", "inputs": {"vae_name": "flux2-vae.safetensors"}},
        "4": {"class_type": "CLIPTextEncode", "inputs": {"text": prompt, "clip": ["2", 0]}},
        "5": {"class_type": "ConditioningZeroOut", "inputs": {"conditioning": ["4", 0]}},
        "6": {"class_type": "CFGGuider", "inputs": {"model": ["1", 0], "positive": ["4", 0], "negative": ["5", 0], "cfg": 1.0}},
        "7": {"class_type": "KSamplerSelect", "inputs": {"sampler_name": "euler"}},
        "8": {"class_type": "Flux2Scheduler", "inputs": {"steps": 8, "width": 1024, "height": 1024}},
        "9": {"class_type": "RandomNoise", "inputs": {"noise_seed": seed}},
        "10": {"class_type": "EmptyFlux2LatentImage", "inputs": {"width": 1024, "height": 1024, "batch_size": 1}},
        "11": {"class_type": "SamplerCustomAdvanced", "inputs": {"noise": ["9", 0], "guider": ["6", 0], "sampler": ["7", 0], "sigmas": ["8", 0], "latent_image": ["10", 0]}},
        "12": {"class_type": "VAEDecode", "inputs": {"samples": ["11", 0], "vae": ["3", 0]}},
        "13": {"class_type": "SaveImage", "inputs": {"images": ["12", 0], "filename_prefix": prefix}},
    }


def post(path, data):
    req = urllib.request.Request(URL + path, data=json.dumps(data).encode(), headers={"Content-Type": "application/json"})
    return json.load(urllib.request.urlopen(req))


def run(name, seed, prompt):
    pid = post("/prompt", {"prompt": graph(prompt, seed, f"err_{name}_{seed}")})["prompt_id"]
    t = time.time()
    while True:
        time.sleep(3)
        h = json.load(urllib.request.urlopen(f"{URL}/history/{pid}"))
        if pid in h:
            st = h[pid]["status"]
            if st.get("status_str") != "success":
                print(name, seed, "FAILED", st, flush=True)
                return
            for o in h[pid]["outputs"].values():
                for img in o.get("images", []):
                    q = f"filename={img['filename']}&subfolder={img['subfolder']}&type={img['type']}"
                    data = urllib.request.urlopen(f"{URL}/view?{q}").read()
                    (OUT / f"{name}_{seed}.png").write_bytes(data)
            print(name, seed, f"{time.time()-t:.0f}s", flush=True)
            return


if __name__ == "__main__":
    names = sys.argv[1].split(",") if len(sys.argv) > 1 else list(CONCEPTS)
    seeds = [int(s) for s in sys.argv[2].split(",")] if len(sys.argv) > 2 else [11, 42]
    extra = sys.argv[3] if len(sys.argv) > 3 else ""
    for n in names:
        for s in seeds:
            run(n, s, STYLE + "\n\nSubject: " + CONCEPTS[n] + (" " + extra if extra else ""))
