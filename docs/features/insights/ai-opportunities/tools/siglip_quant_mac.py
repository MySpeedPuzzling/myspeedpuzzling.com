import time, torch
from transformers import AutoModel, AutoProcessor
m="google/siglip2-so400m-patch14-384"
model=AutoModel.from_pretrained(m).eval(); proc=AutoProcessor.from_pretrained(m)
tm=model.text_model
q=["cats in a library at night"]
ti=proc(text=q, padding="max_length", max_length=64, return_tensors="pt")
with torch.inference_mode(): ref=model.get_text_features(**ti)
qm=torch.ao.quantization.quantize_dynamic(model, {torch.nn.Linear}, dtype=torch.qint8)
for th in (1,4):
    torch.set_num_threads(th)
    with torch.inference_mode():
        for mod,name in ((model,"fp32"),(qm,"int8")):
            for _ in range(2): mod.get_text_features(**ti)
            t=time.time()
            for _ in range(10): out=mod.get_text_features(**ti)
            print(th, name, round((time.time()-t)/10*1000), "ms", "cos", round(torch.nn.functional.cosine_similarity(out,ref).item(),4))
