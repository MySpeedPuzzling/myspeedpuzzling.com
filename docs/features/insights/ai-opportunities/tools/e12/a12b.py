"""E12 A: rules on top of v11. python a12b.py <cut> ..."""
import sys; from c12 import *
a=solves() if '--v12' not in sys.argv else None; rng=np.random.default_rng(5)
def ci(d,m,n0,n1):
    pl=pd.factorize(d.player.values[m])[0]; k=pl.max()+1; A=np.bincount(pl,n0[m],k); B=np.bincount(pl,n1[m],k); q=[]
    for _ in range(300):
        w=np.bincount(rng.integers(0,k,k),minlength=k); q.append(100*((w@B)/(w@A)-1))
    return '[%+.2f,%+.2f]'%tuple(np.percentile(q,[2.5,97.5]))
V='--v12' in sys.argv; C=[x for x in sys.argv[1:] if x!='--v12']
def v12(C):
    d=pd.concat([pd.read_pickle(L+f'V-R-{c}.pkl').query('te') for c in C]); sh=d.sh.values; d['p']=d.p+sh; d['e']=d.e1
    return d
for cut in (['+'.join(C)] if V else C):
    d=v12(C) if V else repeats(cut,a); d=d[d.te&d.n.ge(1)].reset_index(drop=True); d['g']=gapb(d.gap); one=(d.n==1).values; e0=np.abs(d.e.values)
    print('\n########',cut,'rows',len(d),'2nd',one.sum())
    print('-- who is above the reference (v11 centre slower than it): n, really slower %, median actual vs ref %, median said %, signed miss %')
    for nm,ref,m in(('2nd: first',d['first'],one),('3rd+: last',d['last'],~one),('3rd+: best',d['best'],~one),('3rd+: mean3',d['mean3'],~one)):
        R=(d.p-ref).values; A=(d.y-ref).values
        for lo,hi in((0,.03),(.03,.07),(.07,9)):
            x=m&(R>lo)&(R<=hi)
            if x.sum()>20: print(f'  {nm:12s} {100*lo:3.0f}..{100*min(hi,1):3.0f}%  n {x.sum():5d}  slower {100*(A[x]>0).mean():4.0f}  actual {100*np.median(A[x]):+5.1f}  said {100*np.median(R[x]):+5.1f}  signed {100*np.median(d.e.values[x]):+5.1f}  mean gap {d.gap[x].median():.0f}')
    print('-- 2nd tries said slower than the first, by gap'); R=(d.p-d['first']).values
    for g in GAPS:
        x=one&(R>0)&(d.g==g).values
        if x.sum()>10: print(f'  {g:6s} n {x.sum():4d} of {(one&(d.g==g).values).sum():5d}  slower {100*(d.y-d["first"])[x].gt(0).mean():4.0f}  actual {100*np.median((d.y-d["first"])[x]):+5.1f}  said {100*np.median(R[x]):+5.1f} signed {100*np.median(d.e.values[x]):+5.1f}')
    print('-- rules: typical miss vs v11')
    def rule(nm,p,aff):
        e=np.abs(d.y.values-p); s=f'  {nm:34s} affected {aff.sum():5d}: {100*(e[aff].mean()/e0[aff].mean()-1):+6.2f}% {ci(d,aff,e0,e)} signed {100*np.median(d.e.values[aff]):+5.1f} -> {100*np.median((d.y.values-p)[aff]):+5.1f} | all {100*(e.mean()/e0.mean()-1):+5.2f}%'
        sh=p-d.p.values
        h=lambda l,hh,q: 100*((d.e.values-q>=d['q_'+l].values)&(d.e.values-q<=d['q_'+hh].values))[aff].mean()
        below=100*(d.e.values-sh<d.q_l80.values)[aff].mean(); above=100*(d.e.values-sh>d.q_h80.values)[aff].mean()
        print(s,f'| 50/80 {h("l50","h50",0):.0f}/{h("l80","h80",0):.0f} -> {h("l50","h50",sh):.0f}/{h("l80","h80",sh):.0f}, past the fast/slow end {below:.0f}/{above:.0f}')
    P=d.p.values
    for lam in(0,.25,.5):
        x=one&(P>d['first'].values); rule(f'2nd: first + {lam}·excess',np.where(x,d['first']+lam*(P-d['first']),P),x)
    for b in(-.02,-.04):
        x=one&(P>d['first'].values+b); rule(f'2nd: cap at first {100*b:.0f}%',np.where(x,d['first']+b,P),x)
    for nm in('last','best','mean3'):
        for lam in(0,.5):
            x=~one&(P>d[nm].values); rule(f'3rd+: {nm} + {lam}·excess',np.where(x,d[nm]+lam*(P-d[nm]),P),x)
    sl=d[['last','mean3']].max(axis=1).values
    for lam in(0,.5): x=~one&(P>sl); rule(f'3rd+: slower of last, mean3 + {lam}',np.where(x,sl+lam*(P-sl),P),x)
    print('-- cap at the first time, by slice (2nd tries)'); pc=np.where(one&(P>d['first'].values),d['first'].values,P)
    sp=d.Lps if 'Lps' in d else np.log(d.statistical/d.pieces); fast=sp.values<np.quantile(sp,.1); v=np.log(d['view'].fillna(d.statistical)).values; good=(d['first'].values-v)<-.10
    for nm,m in [(g,(d.g==g).values) for g in GAPS]+[('fastest 10 % pace',fast),('first 10+% faster than today\'s first-try view',good),('300+ pieces',(d.pieces>=300).values),('<300 pieces',(d.pieces<300).values),('marked first try',d.fa1.values.astype(bool))]:
        x=one&(P>d['first'].values)&m
        if x.sum()>15: rule(nm,pc,x)
