import os, sys, time, json, statistics as st
import torch, numpy as np
from transformers import AutoModel, AutoProcessor
from PIL import Image
M="google/siglip2-so400m-patch14-384"
Q=["cats in a library at night","red barn in winter","lighthouse by the sea","koťata v košíku","Hund im Garten","パリの夜景","a busy christmas market","dark galaxy with stars","flowers in a blue vase","vintage cars on a street",
   "owl in the forest","colourful candy","harry potter castle","map of the world","sunset over mountains","teddy bears picnic","venice canals","cottage with roses","birds on a branch","bookshelf full of books"]*5
def log(*a): print(*a, flush=True)
t0=time.time()
full=AutoModel.from_pretrained(M).eval(); proc=AutoProcessor.from_pretrained(M)
log("load_s", round(time.time()-t0,1))
TI=[proc(text=[q], padding="max_length", max_length=64, return_tensors="pt") for q in Q]
img=Image.fromarray((np.random.rand(512,512,3)*255).astype('uint8')); VI=proc(images=[img], return_tensors="pt")
qfull=torch.ao.quantization.quantize_dynamic(full,{torch.nn.Linear},dtype=torch.qint8)
res={}
def lat(fn, n):
    fn(); ts=[]
    for i in range(n):
        t=time.perf_counter(); fn(i); ts.append((time.perf_counter()-t)*1000)
    return round(st.median(ts)), round(max(ts))
with torch.inference_mode():
    F=lambda o: o if isinstance(o,torch.Tensor) else o.pooler_output
    ref=F(full.get_text_features(**TI[0])); q=F(qfull.get_text_features(**TI[0]))
    log("int8_cosine", round(torch.nn.functional.cosine_similarity(ref,q).item(),4))
    for th in (1,2,4,8):
        torch.set_num_threads(th)
        for name,m in (("fp32",full),("int8",qfull)):
            res[f"text_{name}_t{th}"]=lat(lambda i=0: m.get_text_features(**TI[i%len(TI)]), 8)
            log(f"text {name} threads {th}: median/max ms", res[f"text_{name}_t{th}"])
    for th in (1,4,8):
        torch.set_num_threads(th)
        for name,m in (("fp32",full),("int8",qfull)):
            res[f"image_{name}_t{th}"]=lat(lambda i=0: m.get_image_features(**VI), 3)
            log(f"image {name} threads {th}: median/max ms", res[f"image_{name}_t{th}"])
# concurrency: W forked workers x T threads, int8 and fp32 text; burst of N queries submitted at once
import multiprocessing as mp
MODEL=None
def init(th, which):
    global MODEL
    torch.set_num_threads(th); MODEL = qfull if which=="int8" else full
def work(i):
    with torch.inference_mode(): MODEL.get_text_features(**TI[i%len(TI)])
    return time.perf_counter()
ctx=mp.get_context("fork")
for which in ("int8","fp32"):
    for W,T in ((4,1),(2,2),(8,1),(4,2)):
        with ctx.Pool(W, initializer=init, initargs=(T,which)) as pool:
            pool.map(work, range(W*2))  # warm
            for N in (20,30,100):
                s=time.perf_counter(); ends=pool.map(work, range(N), chunksize=1)
                l=sorted((e-s)*1000 for e in ends)
                log(f"burst {which} W{W}xT{T} N={N}: total {round((time.perf_counter()-s),2)} s, p50 {round(l[len(l)//2])} ms, p95 {round(l[int(len(l)*.95)-1])} ms, max {round(l[-1])} ms, rate {round(N/(time.perf_counter()-s),1)}/s")
import resource; log("maxrss_MB", round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss/1024))
