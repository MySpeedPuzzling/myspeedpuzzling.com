"""Error-page scenes with Z-Image Turbo on local ComfyUI (:8000), the docs/design-system/prompts recipe:
Q8 GGUF, 9 steps, cfg 1, euler/simple, ModelSamplingAuraFlow shift 3.

Run: python3 generate.py 404,500,403 2,3,4   -> out/z{page}_{seed}.png
"""
import json, pathlib, sys, time, urllib.request

OUT = pathlib.Path(__file__).parent / "out"
URL = "http://127.0.0.1:8000"

STYLE = ("Semi-flat line illustration with soft color fills, the style of modern SaaS app onboarding illustrations. Every shape has a consistent dark navy blue outline (#2b3445, about 2px, rounded caps and joins). Inside the outlines, soft pastel fills with very subtle gradients. Rounded, friendly geometry, no sharp corners. Small horizontal navy dash marks as motion lines. Light, approachable, slightly whimsical, not childish. Palette: coral-salmon pink (#EC726F) as the main accent, sky blue (#69b3fe) as secondary, soft lavender-purple (#4e54c8) for depth, a touch of teal, near-white blue-gray for light areas. Pure white background, no frame, balanced compact composition.")
ANAT = ("Every jigsaw piece is a FLAT, THIN classic jigsaw piece seen from the front (flat 2D shape, NOT a cube, NOT a block), exactly like the standard puzzle-piece icon: a rounded square where each side has exactly one round knob on a narrow neck or one matching round socket, all knobs the same size, never wavy, never blobby, never two bumps on one side. Few large pieces only. No text, no letters, no numbers anywhere.")
SUBJ = {
 "404": "Front view, eye level. A cute coral jigsaw-piece character with a simple happy face, tiny arms and legs and a small detective hat holds a big magnifying glass and peers curiously into the empty piece-shaped hole of a nearly finished upright puzzle standing on a small wooden easel beside it. The puzzle on the easel is made of only six large pieces in sky blue, lavender and teal, one piece is missing so a white piece-shaped hole shows. A small question mark bubble floats above the character's head. A few small dots and dash motion lines. Playful, calm, curious.",
 "500": "Front view, eye level. A sky-blue jigsaw-piece character with a simple dizzy face and a zig-zag crack across its body sits on the ground with a big bandage plaster on the crack, little stars circling its head. Next to it a cheerful coral jigsaw-piece character with tiny arms and legs, wearing a small yellow hard hat, holds a wrench and an open toolbox, fixing it. A few small dots and dash motion lines. Funny light mishap mood, friendly, not dramatic.",
 "403": "Front view, eye level. A coral jigsaw-piece character wearing small black sunglasses stands with its tiny arms crossed like a friendly club bouncer, next to a short velvet rope between two golden posts; a small sign on the rope shows only a padlock icon. In front of the rope a small sky-blue jigsaw-piece character with a surprised face holds out its tiny hand. A few small dots and dash motion lines. Funny, friendly 'not allowed in' mood.",
}

def graph(prompt, seed, prefix, w=1024, h=1024):
    return {
        "1": {"class_type": "UnetLoaderGGUF", "inputs": {"unet_name": "z_image_turbo-Q8_0.gguf"}},
        "2": {"class_type": "ModelSamplingAuraFlow", "inputs": {"model": ["1", 0], "shift": 3.0}},
        "3": {"class_type": "CLIPLoader", "inputs": {"clip_name": "qwen_3_4b.safetensors", "type": "lumina2", "device": "default"}},
        "4": {"class_type": "CLIPTextEncode", "inputs": {"text": prompt, "clip": ["3", 0]}},
        "5": {"class_type": "ConditioningZeroOut", "inputs": {"conditioning": ["4", 0]}},
        "6": {"class_type": "EmptySD3LatentImage", "inputs": {"width": w, "height": h, "batch_size": 1}},
        "7": {"class_type": "KSampler", "inputs": {"seed": seed, "steps": 9, "cfg": 1.0, "sampler_name": "euler", "scheduler": "simple", "denoise": 1.0,
               "model": ["2", 0], "positive": ["4", 0], "negative": ["5", 0], "latent_image": ["6", 0]}},
        "8": {"class_type": "VAELoader", "inputs": {"vae_name": "z_image_ae.safetensors"}},
        "9": {"class_type": "VAEDecode", "inputs": {"samples": ["7", 0], "vae": ["8", 0]}},
        "10": {"class_type": "SaveImage", "inputs": {"images": ["9", 0], "filename_prefix": prefix}},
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
    OUT.mkdir(exist_ok=True)
    for s in sys.argv[2].split(","):
        for n in sys.argv[1].split(","):
            run("z" + n, int(s), STYLE + "\n\nSubject: " + SUBJ[n] + " " + ANAT)
