"""E10 lab (../../10-gap-experiments.md): the explicit v11 terms, the leak checks and the ranges. python terms.py (after flexible.py)
Needs numpy, pandas, lightgbm. LAB = the folder with r-*.csv (evaluate-predictions --repeats-csv) and solves.csv (solves.sql)."""
import contextlib, io, os
from flexible import *

def hub(X,y,w,delta=.15,it=25):
    X=np.c_[np.ones(len(X)),X]; b=np.zeros(X.shape[1])
    for _ in range(it):
        r=y-X@b; h=w*np.where(np.abs(r)<=delta,1,delta/np.maximum(np.abs(r),1e-9)); A=(X*h[:,None]).T@X+1e-6*np.eye(X.shape[1]); b=np.linalg.solve(A,(X*h[:,None]).T@y)
    return b
def T(d):
    g=np.log(1+d.gap.values/30); m3=np.clip(d.d_mean3.values,-.4,.4); t={}
    t['recent']=[m3,np.minimum(m3-.08,0)]
    t['puzzle']=[d.pzr.values]
    t['close']=[np.maximum(0,np.log(15/(1+d.prevgap.fillna(999).values)))]
    t['pace']=[d.lps.values-1.9]
    t['like']=[d.rsim.values]
    return t
def fitp(d,names,ci=False,label=None,sides=True):
    te=d.after_cut==1; tr=(~te).values; end=d.solved[tr].max(); w=2.**(-(end-d.solved.values)/86400/120); t=T(d); X=np.column_stack(sum((t[n] for n in names),[])); X=np.c_[X,np.log(1+d.gap.values)]
    p=np.zeros(len(d)); B=[]
    for s in((d.gap<30).values,((d.gap>=30)&(d.gap<60)).values,(d.gap>=60).values) if sides else (np.ones(len(d),bool),):
        b=hub(X[tr&s],d.e.values[tr&s].clip(-.5,.5),w[tr&s]); p[s]=(np.c_[np.ones(s.sum()),X[s]]@b); B.append(b.round(3))
    line(label or '+'.join(names),d,p,te,ci=ci); return p,B
D=[]
for f in('r-0901.g.pkl','r-1001.g.pkl'):
    d=pd.read_pickle(f); d=d[d.n.notna()&d.lview.notna()].reset_index(drop=True); d['lps']=d.Lstatistical-d.lpc; D.append(d)
V=os.environ['LAB']+'/'
a=pd.read_csv(V+'solves.csv'); a=a[(a.type=='solo')&(a.unboxed.astype(str).isin(['f','False']))]
a['res']=np.where((a.stat>0)&(a.method=='personal'),np.log(a.seconds/a.stat.where(a.stat>0)).clip(-1,1),np.nan)
own={k:(x.solved.values,x.tracked.values) for k,x in a.groupby(['player_id','puzzle_id'])}
z=a[a.res.notna()]; Z={k:(x.solved.values,x.tracked.values,x.res.values,x.player_id.values) for k,x in z.groupby('puzzle_id')}
A=['recent','puzzle','close','pace']
for d in D:
    for c_ in('rsim','rlong10'): d[c_]=d[c_].fillna(0)
    te=d.after_cut==1; print('\n## test',int(te.sum()))
    late=np.zeros(len(d),bool); pz=np.zeros(len(d))
    for i,(p,u,s,t) in enumerate(zip(d.player,d.puzzle,d.solved,d.tracked)):
        o=own[(p,u)]; late[i]=((o[0]<s)&(o[1]>t)).any()
        y=Z.get(u); k=(y[0]<=s)&(y[1]<t)&(y[3]!=p) if y else None; pz[i]=y[2][k].sum()/(k.sum()+10) if y else 0.
    fresh=(d.tracked-d.solved).between(-86400,2*86400).values
    with contextlib.redirect_stdout(io.StringIO()): p,_=fitp(d,A)
    n=lambda m:'%.2f%% (n=%d)'%(100*((d.e-p)[m].abs().mean()/d.e[m].abs().mean()-1),m.sum())
    print('added within 2 days, nothing back-filled later:',{k:n(m&fresh&~late) for k,m in mk(d,te).items()}); print('the rest',n(te&~(fresh&~late)))
    old=d.pzr.copy(); d['pzr']=pz; fitp(d,A,label='puzzle: only tracked before'); d['pzr']=old
    mo=pd.to_datetime(d.solved,unit='s').dt.to_period('M'); print('by month',{str(m):n(te&(mo==m)) for m in sorted(mo[te].unique())})
    fitp(d,A+['like'],label='4 + like'); fitp(d,['recent','pace'],label='recent+pace'); fitp(d,['recent','puzzle'],label='recent+puzzle')
    f=d.n==1; print('first repeat',n(te&f),'later',n(te&~f)); b=(d.n>=3)&(d.span<=60)&d.gap.between(90,365); r=d.e-p
    dd=(r.abs()-d.e.abs())[te&b]; print('close then break: diff %.4f se %.4f'%(dd.mean(),dd.std()/len(dd)**.5))
    # players: share whose typical miss gets better, 20+ test repeats
    g=pd.DataFrame(dict(p=d.player,a=d.e.abs(),b=r.abs()))[te].groupby('p'); q_=g.mean()[g.size()>=20]; print('players 20+ repeats',len(q_),'better',round((q_.b<q_.a).mean(),2))
    # the window: standardised by v10's width, quantiles refitted before the cut by gap bucket x spread quartile
    wd=np.log(d.v10_h80/d.v10_l80); sq=np.digitize(d.spread,np.quantile(d.spread[~te],[.25,.5,.75])); cell=d.sh*4+sq; zz=r/wd
    def qs(m):
        x=zz[m&~te]; return np.quantile(x,[.1,.25,.75,.9]) if len(x)>=200 else None
    Q=np.zeros((len(d),4))
    for c_ in np.unique(cell):
        m=cell==c_; v=qs(m); v=qs(d.sh==c_//4) if v is None else v; Q[m]=v
    print('refitted ranges 50/80 and width vs v10:',{k:'%.1f/%.1f  x%.3f'%(100*((zz>=Q[:,1])&(zz<=Q[:,2]))[m].mean(),100*((zz>=Q[:,0])&(zz<=Q[:,3]))[m].mean(),((Q[:,3]-Q[:,0])[m]).mean()) for k,m in mk(d,te).items()})
