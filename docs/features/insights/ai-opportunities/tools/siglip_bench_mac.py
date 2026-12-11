import time, torch, sys
from transformers import AutoModel, AutoProcessor
from PIL import Image
import numpy as np
m="google/siglip2-so400m-patch14-384"
t0=time.time(); model=AutoModel.from_pretrained(m, torch_dtype=torch.float32).eval(); proc=AutoProcessor.from_pretrained(m)
print("load s", round(time.time()-t0,1))
tp=sum(p.numel() for p in model.text_model.parameters())/1e6; vp=sum(p.numel() for p in model.vision_model.parameters())/1e6
print(f"params text {tp:.0f}M vision {vp:.0f}M")
img=Image.fromarray((np.random.rand(384,384,3)*255).astype('uint8'))
q=["cats in a library at night"]
for th in (1,2,4,8):
    torch.set_num_threads(th)
    with torch.inference_mode():
        ti=proc(text=q, padding="max_length", max_length=64, return_tensors="pt")
        for _ in range(2): model.get_text_features(**ti)
        t=time.time(); n=5
        for _ in range(n): model.get_text_features(**ti)
        tt=(time.time()-t)/n*1000
        vi=proc(images=[img], return_tensors="pt")
        model.get_image_features(**vi)
        t=time.time(); n=3
        for _ in range(n): model.get_image_features(**vi)
        vt=(time.time()-t)/n*1000
    print(f"threads {th}: text {tt:.0f} ms, image {vt:.0f} ms")
import resource; print("maxrss MB", resource.getrusage(resource.RUSAGE_SELF).ru_maxrss/1e6)
