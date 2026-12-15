# v13 against v12 on php_run.php's rows: python php_score.py <cut> <end>, LAB = the folder
import sys,os,numpy as np,pandas as pd
cut,end=sys.argv[1:3]; d=pd.read_csv(f"{os.environ['LAB']}/v13-{cut}.csv"); d=d[d.solved<pd.Timestamp(end).timestamp()]; s=np.log(d.seconds)
a,b=abs(s-np.log(d.v12)).values,abs(s-np.log(d.v13)).values; c=pd.factorize(d.player)[0]; K=c.max()+1; rng=np.random.default_rng(1); W=[np.bincount(rng.integers(0,K,K),minlength=K) for _ in range(1000)]
mv=abs(np.log(d.v13/d.v12)).values; big=mv>=np.quantile(mv,.9); pin=lambda C:sum(np.maximum(q*(s-np.log(d[k])),(q-1)*(s-np.log(d[k]))) for k,q in zip(C,(.1,.25,.75,.9))).values
A,B=['l80','l50','h50','h80'],['m80','m50','n50','n80']; P,Q=pin(A),pin(B); hit=lambda C,m:'%.1f/%.1f'%(100*((d.seconds>=d[C[1]])&(d.seconds<=d[C[2]]))[m].mean(),100*((d.seconds>=d[C[0]])&(d.seconds<=d[C[3]]))[m].mean())
def ch(x,y,m):
    X,Y=np.bincount(c[m],x[m],K),np.bincount(c[m],y[m],K); z=[100*((w@Y)/(w@X)-1) for w in W]; return '%+.2f%% [%+.2f,%+.2f]'%(100*(Y.sum()/X.sum()-1),*np.percentile(z,[2.5,97.5]))
print(cut,end,'v12 against v11 %s'%ch(abs(s-np.log(d.v11)).values,a,mv>=0))
for n,m in {'all':mv>=0,'<30':(d.kind<3).values,'30-59':d.kind.isin([3,4,5]).values,'later 60+':d.kind.isin([6,8]).values,'second 60+':(d.kind==7).values,'moved most':big,'second try':(d.solves==1).values,'later try':(d.solves>1).values,'10+ before':(d.solves>=10).values,'10-19, <30':(d.solves.between(10,19)&(d.kind<3)).values}.items(): print(f'  {n:11s} n {m.sum():6d} bias {100*(s-np.log(d.v12))[m].mean():+.2f} -> {100*(s-np.log(d.v13))[m].mean():+.2f} miss {ch(a,b,m)} ranges {ch(P,Q,m)} hold {hit(A,m)} -> {hit(B,m)}')
for n,m in {'second try':(d.solves==1).values,'later try':(d.solves>1).values}.items(): print(f'  said slower than last time, {n}: {100*(d.v12>d["last"])[m].mean():.2f} -> {100*(d.v13>d["last"])[m].mean():.2f} %')
mo=pd.to_datetime(d.solved,unit='s').dt.strftime('%Y-%m').values; print('  months',{k:round(100*(b[mo==k].sum()/a[mo==k].sum()-1),2) for k in sorted(set(mo))})
