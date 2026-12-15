from c12 import *
def hub(M,y,w,it=25,ridge=1e-6):
    b=np.zeros(M.shape[1])
    for _ in range(it): r=y-M@b; h=w*np.where(np.abs(r)<=.08,1,.08/np.maximum(np.abs(r),1e-9)); b=np.linalg.solve((M*h[:,None]).T@M+ridge*np.eye(M.shape[1]),(M*h[:,None]).T@y)
    return b
def boot(d,nm,cut,seed=4,show=True):
    rng=np.random.default_rng(seed); tr,te=d.tr.values,d.te.values; y=d.e.values; t=d.solved.values[tr]; w=.5**((t.max()-t)/86400/180); pid=pd.factorize(d.player.values[te])[0]; K=pid.max()+1; B=[np.bincount(rng.integers(0,K,K),minlength=K) for _ in range(300)]; e0=np.abs(y)
    if show: print(f'\n#### {cut} {nm} test {te.sum()}')
    def cell(e,m):
        q=m[te]; a=np.bincount(pid[q],e0[te][q],K); b=np.bincount(pid[q],e[te][q],K); bs=[100*((c@b)/(c@a)-1) for c in B if c@a>0]; return f'{100*(b.sum()/a.sum()-1):+5.2f} [{np.percentile(bs,2.5):+.2f},{np.percentile(bs,97.5):+.2f}]'
    def line(k,X,slices={},fitrows=None):
        M=np.column_stack([np.ones(len(d))]+X); f=tr if fitrows is None else tr&fitrows; wf=w if fitrows is None else w[fitrows[tr]]; b=hub(M[f],y[f],wf); s=M@b; e=np.abs(y-s)
        if show: print(f'  {k:38s} all {cell(e,te)}  '+' | '.join(f'{a} (n {int((te&m).sum())}) {cell(e,te&m)} s {100*np.median(y[te&m]):+.1f}>{100*np.median((y-s)[te&m]):+.1f}' for a,m in slices.items()),' coef',np.round(b,3),flush=True)
        return b,s
    return line
