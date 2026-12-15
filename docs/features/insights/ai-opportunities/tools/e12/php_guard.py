import sys,os,numpy as np,pandas as pd
L=sys.argv[1]+'/'; a,b=sys.argv[2],sys.argv[3]   # tags; '' -> 'base'
ts=lambda d: pd.Timestamp(d,tz='UTC').timestamp()
END={'2026-09-01':'2027-01-01','2026-06-01':'2026-09-01','2026-03-01':'2026-06-01'}; Q=np.array([.1,.25,.75,.9]); k=['player','puzzle','solved','tracked']
pin=lambda y,q:np.maximum(Q*(y[:,None]-q),(Q-1)*(y[:,None]-q)).mean(1)
for cut in sys.argv[4:]:
  for kind,m in(('repeats','v11'),('first-tries','v7')):
    base=pd.read_csv(L+f'{kind}-{cut}.csv').drop_duplicates(k); A,B=[pd.read_csv(L+f'php-{kind}-{cut}{t}.csv').drop_duplicates(k) for t in(a,b)]
    d=base[k+['seconds',m]+[f'{m}_{x}' for x in('l80','l50','h50','h80')]].merge(A,on=k).merge(B,on=k,suffixes=('_A','_B')); d=d.sort_values(['player','solved','tracked']); d=d[(d.solved>=ts(cut))&(d.solved<ts(END[cut]))]
    y=np.log(d.seconds.values); pid=pd.factorize(d.player)[0];K=pid.max()+1;rng=np.random.default_rng(1);W=[np.bincount(rng.integers(0,K,K),minlength=K) for _ in range(400)]
    q=lambda p,s:np.log(d[[f'{p}_{x}{s}' for x in('l80','l50','h50','h80')]].values)
    M={'base':(np.abs(y-np.log(d[m].values)),q(m,'')),'A':(np.abs(y-np.log(d.v12_A.values)),q('v12','_A')),'B':(np.abs(y-np.log(d.v12_B.values)),q('v12','_B'))}
    far=lambda n:np.log1p((n-7)/30)-1e-9
    ga,gb=d.away_A.values>=far(30),d.away_B.values>=far(30)
    late=(np.floor(d.tracked/86400)-np.floor(d.solved/86400)).values>1
    G={'all':y>-9,'changed inputs':(np.abs(d.away_A-d.away_B)>1e-9).values|(np.abs(d.returning_A-d.returning_B)>1e-9).values,'away changed':(np.abs(d.away_A-d.away_B)>1e-9).values,'30+ in A, not B':ga&~gb,'30+ in A':ga,'30+ in B':gb,'30+ in B, recorded in time':gb&~late,'recorded late':late,'clean history (30+ after cut)':(d.groupby('player').cumcount()>=30).values}
    def cmp(x,z,g):
        P=np.bincount(pid[g],x[g],K);R=np.bincount(pid[g],z[g],K); bs=[100*((w@R)/(w@P)-1) for w in W if w@P>0]; return f'{100*(R.sum()/P.sum()-1):+.2f}% [{np.percentile(bs,2.5):+.2f},{np.percentile(bs,97.5):+.2f}]'
    hit=lambda t,g:'%.0f/%.0f'%(100*((y>=M[t][1][:,1])&(y<=M[t][1][:,2]))[g].mean(),100*((y>=M[t][1][:,0])&(y<=M[t][1][:,3]))[g].mean())
    print(f'== {cut} {kind} {a or "base"} -> {b or "base"}; n {len(d)}')
    for n,g in G.items():
        if g.sum()<30: print(f'  {n:28s} n {g.sum()}'); continue
        print(f'  {n:28s} n {g.sum():6d} pl {len(set(pid[g])):5d} | miss A/base {cmp(M["base"][0],M["A"][0],g)} B/base {cmp(M["base"][0],M["B"][0],g)} B/A {cmp(M["A"][0],M["B"][0],g)} | ranges A/base {cmp(pin(y,M["base"][1]),pin(y,M["A"][1]),g)} B/base {cmp(pin(y,M["base"][1]),pin(y,M["B"][1]),g)} B/A {cmp(pin(y,M["A"][1]),pin(y,M["B"][1]),g)} | hold {hit("base",g)} > {hit("A",g)} > {hit("B",g)}')
