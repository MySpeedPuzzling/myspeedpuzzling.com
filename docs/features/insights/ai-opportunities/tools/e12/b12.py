"""E12 B: the model's own track record per player. python b12.py <cut> [quick]"""
import sys, itertools; from c12 import *
from scipy.stats import spearmanr
cut=sys.argv[1]; a=solves(); R=repeats(cut,a); F=firsts(cut)
R['s']='r'; F['s']='f'; keep=['player','puzzle','solved','tracked','s','size','pieces','seconds','y','p','e','w','q_l80','q_l50','q_h50','q_h80','te','tr','spread']
R['k']=np.nan; F['gap']=np.nan
d=pd.concat([F[keep+['k','gap','difficulty','experience','pace_source']],R[keep+['k','gap']]]).sort_values(['player','solved','tracked']).reset_index(drop=True)
d=d[d.q_h80.notna()&(d.q_h80>d.q_l80)].reset_index(drop=True)
# standardised miss: |e| in units of the stated window, 1 = the typical one of its kind
d['z']=d.e/d.w; az=d.z.abs().clip(upper=4); m0=az[d.tr].groupby(d.s).mean(); d['x']=az/d.s.map(m0)
print('########',cut,{s:(int((d.s==s).sum()),int((d.te&(d.s==s)).sum())) for s in 'fr'},'mean |z|',m0.round(3).to_dict())
pl=pd.factorize(d.player)[0]; st=(d.s=='r').values.astype(int); sz=pd.factorize(d['size'])[0]; day=d.solved.values/86400; x=d.x.values; e=d.e.clip(-.5,.5).values; z=d.z.clip(-4,4).values
def ew(h,key,val=x,days=None):
    """strictly-before decayed sum and weight of val per key: h = half-life in results, days = half-life in days"""
    S=np.zeros(len(d)); W=np.zeros(len(d)); mem={}; f=.5**(1/h) if h else 1.
    for i in range(len(d)):
        k=key[i]; m=mem.get(k)
        if m is None: s=w=0.; t=day[i]
        else:
            s,w,t=m
            if days: q=.5**((day[i]-t)/days); s*=q; w*=q; t=day[i]
        S[i]=s; W[i]=w; mem[k]=(s*f+val[i],w*f+1,t)
    return S,W
def other(h,val=x):
    """the other stream's record before each row"""
    S=np.zeros(len(d)); W=np.zeros(len(d)); mem={}; f=.5**(1/h)
    for i in range(len(d)):
        m=mem.get((pl[i],1-st[i]));
        if m: S[i],W[i]=m
        s,w=mem.get((pl[i],st[i]),(0.,0.)); mem[(pl[i],st[i])]=(s*f+val[i],w*f+1)
    return S,W
kp=list(zip(pl,st)); kz=list(zip(pl,st,sz)); both=list(pl)
T={'own kind, last ~5':ew(5,kp),'own kind, last ~10':ew(10,kp),'own kind, last ~20':ew(20,kp),'own kind, last ~50':ew(50,kp),'own kind, all':ew(None,kp),'own kind, 60 days':ew(None,kp,days=60),'own kind, 180 days':ew(None,kp,days=180),'own kind + same size, ~20':ew(20,kz),'other kind, ~20':other(20),'both kinds, ~20':ew(20,both)}
sh=lambda t,k: (t[0]+k)/(t[1]+k)
print('\n== 1. signal: rank correlation of the record with the size of the next standardised miss, and the miss by quintile of the record (1 = typical)')
for s,nm in(('f','first tries'),('r','repeats')):
    te=(d.te&(d.s==s)).values; print(nm,te.sum())
    for k,t in T.items():
        v=sh(t,10); m=te&(t[1]>=3); q=pd.qcut(v[m],5,labels=False,duplicates='drop'); g=pd.Series(x[m]).groupby(q).mean()
        print(f'  {k:28s} n {m.sum():6d} rho {spearmanr(v[m],x[m])[0]:+.3f}  quintiles',' '.join(f'{i:.2f}' for i in g))
    sp=pd.qcut(d.spread[te],5,labels=False,duplicates='drop'); print('  today: spread quintiles        rho %+.3f '%spearmanr(d.spread[te],x[te])[0],' '.join('%.2f'%i for i in pd.Series(x[te]).groupby(sp.values).mean()))
Q=np.array([.1,.25,.75,.9]); q0=d[['q_l80','q_l50','q_h50','q_h80']].values; ee=d.e.values
def pin(q,m): u=ee[m,None]-q[m]; return np.maximum(Q*u,(Q-1)*u).mean(1)
def recal(q,s):
    """4 constants on the window before the cut, so every variant is compared at the same promised coverage"""
    tr=(d.tr&(d.s==s)).values; o=q.copy()
    for j in range(4): r=ee[tr]/q[tr,j]; c=np.quantile(r[np.isfinite(r)],Q[j] if j>=2 else 1-Q[j]); o[:,j]=q[:,j]*c
    return o
rng=np.random.default_rng(2)
def rep(nm,q,b,m,w=None):
    P0,P1=pin(b,m),pin(q,m); pid=pd.factorize(pl[m])[0]; K=pid.max()+1; A=np.bincount(pid,P0,K); B=np.bincount(pid,P1,K); bs=[]
    for _ in range(200): c=np.bincount(rng.integers(0,K,K),minlength=K); bs.append(100*((c@B)/(c@A)-1))
    c5=((ee>=q[:,1])&(ee<=q[:,2]))[m]; c8=((ee>=q[:,0])&(ee<=q[:,3]))[m]
    n=np.bincount(pid); pc=np.bincount(pid,c8)/n; pc=pc[n>=20]
    print(f'  {nm:40s} pinball {100*(P1.mean()/P0.mean()-1):+5.2f}% [{np.percentile(bs,2.5):+.2f},{np.percentile(bs,97.5):+.2f}]  50/80 {100*c5.mean():.1f}/{100*c8.mean():.1f}  width {100*((q[:,3]-q[:,0])[m].mean()/(b[:,3]-b[:,0])[m].mean()-1):+5.1f}%  players (20+): 80% holds <65: {100*(pc<.65).mean():.0f}%, >93: {100*(pc>.93).mean():.0f}%, spread {pc.std():.3f}')
def fac(t,k,b,lo=.6,hi=1.7): return np.clip(sh(t,k)**b,lo,hi)
best={}
print('\n== 2. personal width factor: (record shrunk to 1)^b; h, k, b chosen on the window before the cut')
for s,nm in(('f','first tries'),('r','repeats')):
    tr=(d.tr&(d.s==s)).values; te=(d.te&(d.s==s)).values; base=recal(q0,s); print(nm); rep('as it is today',q0,base,te); rep('today, 4 constants refitted',base,base,te)
    dec=pd.cut(d.spread,np.r_[-1,np.quantile(d.spread[tr],np.arange(.1,1,.1)),99],labels=False,duplicates='drop').values; G=d['size'].values; qs=base.copy()
    for (g,c),ix in d[d.s==s].groupby([G[(d.s==s).values],dec[(d.s==s).values]]).groups.items():
        i=np.asarray(ix); i_t=i[tr[i]]
        if len(i_t)>=300:
            for j in range(4): r=ee[i_t]/base[i_t,j]; qs[i,j]=base[i,j]*np.quantile(r,Q[j] if j>=2 else 1-Q[j])
    rep('finer consistency (deciles x size)',qs,base,te)
    res=[]
    for k_,t in T.items():
        for k in(3,10,30):
            for b in(.3,.5,.7,1.): q=recal(q0*fac(t,k,b)[:,None],s); res.append((pin(q,tr).mean(),k_,k,b))
    res.sort(); seen=set()
    for v,k_,k,b in res:
        if k_ in seen: continue
        seen.add(k_); rep(f'{k_} k{k} b{b}',recal(q0*fac(T[k_],k,b)[:,None],s),base,te)
    v,k_,k,b=res[0]; best[s]=(k_,k,b); qb=recal(q0*fac(T[k_],k,b)[:,None],s); d.loc[d.s==s,['n0','n1','n2','n3']]=qb[(d.s==s).values]; d.loc[d.s==s,['b0','b1','b2','b3']]=base[(d.s==s).values]; d.loc[d.s==s,'f_']=fac(T[k_],k,b)[(d.s==s).values]; d.loc[d.s==s,'rec']=sh(T[k_],k)[(d.s==s).values]; d.loc[d.s==s,'nrec']=T[k_][1][(d.s==s).values]
    # own + other
    o=T['other kind, ~20']; q=recal(q0*(fac(T[k_],k,b)*fac(o,10,.3))[:,None],s); rep('best + other kind^0.3',q,base,te)
    print('  chosen:',best[s])
d.to_pickle(L+f'b-{cut}.pkl')
