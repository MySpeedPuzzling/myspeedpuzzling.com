"""E12 C1 + B3: terms on the centre (v11 for repeats, v7 for first tries). Fitted on the rows before the cut (Huber, half-life
180 days), judged on the test rows. python m12.py <cut>"""
import sys; from c12 import *
cut=sys.argv[1]; rng=np.random.default_rng(4)
def hub(M,y,w,it=25,ridge=1e-6):
    b=np.zeros(M.shape[1])
    for _ in range(it): r=y-M@b; h=w*np.where(np.abs(r)<=.08,1,.08/np.maximum(np.abs(r),1e-9)); b=np.linalg.solve((M*h[:,None]).T@M+ridge*np.eye(M.shape[1]),(M*h[:,None]).T@y)
    return b
def past(d,h,K,keys):
    "shrunk, decayed mean of the signed misses strictly before"
    v=d.e.clip(-.4,.4).values; o=np.zeros(len(d)); m={}; f=.5**(1/h)
    for i,k in enumerate(keys): s,w=m.get(k,(0.,0.)); o[i]=s/(w+K); m[k]=(s*f+v[i],w*f+1)
    return o
def run(nm,d,sets,slices):
    tr,te=d.tr.values,d.te.values; y=d.e.values; t=d.solved.values[tr]; w=.5**((t.max()-t)/86400/180); pid=pd.factorize(d.player.values[te])[0]; K=pid.max()+1; B=[np.bincount(rng.integers(0,K,K),minlength=K) for _ in range(300)]; e0=np.abs(y)
    def line(e,m):
        q=m[te]; a=np.bincount(pid[q],e0[te][q],K); b=np.bincount(pid[q],e[te][q],K); bs=[100*((c@b)/(c@a)-1) for c in B if c@a>0]; return f'{100*(b.sum()/a.sum()-1):+5.2f} [{np.percentile(bs,2.5):+.2f},{np.percentile(bs,97.5):+.2f}]'
    print(f'\n#### {cut} {nm} test {te.sum()}  '+' | '.join(f'{k}: n {int((te&m).sum())} signed {100*np.median(y[te&m]):+.1f}' for k,m in slices.items()))
    for k,X in sets.items():
        M=np.column_stack([np.ones(len(d))]+X); b=hub(M[tr],y[tr],w); s=M@b; e=np.abs(y-s)
        print(f'  {k:40s} all {line(e,te)}  '+' | '.join(f'{a} {line(e,te&m)} s {100*np.median((y-s)[te&m]):+.1f}' for a,m in slices.items()),' coef',np.round(b,3))
F=pd.read_pickle(L+f'F-{cut}.pkl'); R=pd.read_pickle(L+f'R-{cut}.pkl')
for d,nm in((F,'FIRST TRIES on v7'),(R,'REPEATS on v11')):
    i=d.idle.fillna(0).values; bl=d.blen.fillna(0).values; bk=d.back.fillna(999).values; far=np.log(1+np.maximum(i-7,0)/30); st=[(i>a)&(i<=b) for a,b in((14,30),(30,60),(60,120),(120,9999))]; st=[x*1. for x in st]
    ret=np.where((bk>0)&(bl>0),np.log(1+np.maximum(bl-7,0)/30)*.5**(bk/3),0.); lazy=-np.log1p(np.minimum(d.r90.fillna(0).values,60)); S={'idle 15-30':(i>14)&(i<=30),'idle 31-60':(i>30)&(i<=60),'idle 61+':i>60,'days 2-4 back (60+)':(d.back60.fillna(999).values>=1)&(d.back60.fillna(999).values<=3)}
    P10=past(d,10,5,list(d.player)); P20=past(d,20,10,list(d.player)); P50=past(d,50,20,list(d.player)); PZ=past(d,20,10,list(zip(d.player,d['size'])))
    sets={'constant only':[], 'idle':[far],'idle steps':st,'idle + return':[far,ret],'little activity (90 d)':[lazy],'idle + activity':[far,lazy],'own misses ~10':[P10],'own misses ~20':[P20],'own misses ~50':[P50],'own misses ~50 + same size':[P50,PZ],'own misses ~50 + idle':[P50,far],'own ~50 + idle + activity':[P50,far,lazy]}
    if 'gap' in d:
        g=np.log1p(d.gap.values); reg=(i<=14)&(d.r90.values>=20); long_=d.gap.values>=60; S['gap 60+, idle <=14']=long_&(i<=14); S['gap 60+, under 1.5 active days a week']=long_&(d.rgap.values<1.5); rg=-np.log1p(np.minimum(d.rgap.fillna(3).values,7))*long_
        sets.update({'puzzle gap x regular':[reg*1.,reg*g],'activity in the gap (60+)':[long_*1.,rg],'idle + activity in the gap':[far,long_*1.,rg],'idle x gap':[far,far*g],'own 50 + idle + activity in the gap':[P50,far,long_*1.,rg]})
    run(nm,d,sets,S)
