"""E12: candidate v12 as one thing, fitted on the rows before the cut, judged after it. python v12.py <cut> [final]
centre (repeats) = v11 + a + b1 own x (gap < 60) + b2 own x (gap 60+) + c far     own = shrunk decayed mean signed miss of v11 (half-life 10, kappa 5),
                                                                                  far = ln(1 + max(idle - 7, 0) / 30)
centre (first tries) = v7 (or + c far)
width  = today's x exp(t0 + t1 record50 + t2 record-of-the-size20 + t3 far + t4 far-of-the-last-30+-day-break x .5^(results since it / 3)), clipped 0.6-1.8;
         first tries: never narrower than today's on an unusual puzzle (solved by under 5 players, or difficulty 1.25+)"""
import sys; from c12 import *; from m12lib import boot; from o12 import past; from act import back; from scipy.optimize import minimize
Q=np.array([.1,.25,.75,.9])
def record(d,x,h,k,keys):
    """ln of the shrunk decayed mean of the standardised |miss| on earlier days, recorded before this one"""
    day=np.floor(d.solved.values/86400); trk=d.tracked.values; o=np.zeros(len(d)); n=np.zeros(len(d)); f=.5**(1/h); L_=int(4*h)
    for _,ix in d.groupby(keys,sort=False).indices.items():
        ix=np.sort(ix)
        for a,i in enumerate(ix):
            q=ix[max(0,a-L_-40):a]; q=q[(day[q]<day[i])&(trk[q]<=trk[i])][-L_:]
            if len(q): w=f**np.arange(len(q)-1,-1,-1); o[i]=np.log((w@x[q]+k)/(w.sum()+k)); n[i]=len(q)
    return o,n
def far(v): return np.log1p(np.maximum(np.nan_to_num(v)-7,0)/30)
def scale(X,x,tr,t):
    A=np.column_stack(X)[tr]; y=x[tr]; w=.5**((t[tr].max()-t[tr])/86400/180)
    f=lambda th:(w*((c:=th[0]+A@th[1:])+y*np.exp(-c))).sum()/w.sum()
    g=lambda th:(lambda r:np.r_[(w*r).sum(),(w[:,None]*r[:,None]*A).sum(0)]/w.sum())(1-y*np.exp(-(th[0]+A@th[1:])))
    th=minimize(f,np.zeros(A.shape[1]+1),jac=g,method='BFGS').x; return th,np.clip(np.exp(th[0]+np.column_stack(X)@th[1:]),.6,1.8)
def cal(q,e,tr):
    o=q.copy()
    for j in range(4): o[:,j]=q[:,j]*np.quantile(e[tr]/q[tr,j],Q[j] if j>=2 else 1-Q[j])
    return o
def pin(e,q): u=e[:,None]-q; return np.maximum(Q*u,(Q-1)*u).mean(1)
hit=lambda e,q,m:'%.0f/%.0f'%(100*((e>=q[:,1])&(e<=q[:,2]))[m].mean(),100*((e>=q[:,0])&(e<=q[:,3]))[m].mean())
def build(d,kind,cut,show=False):
    d=back(d[d.q_h80>d.q_l80].reset_index(drop=True)); tr=d.tr.values; t=d.solved.values; I=far(d.ki.fillna(0).values); q0=d[['q_l80','q_l50','q_h50','q_h80']].values
    line=boot(d,kind,cut,show=show); sh=np.zeros(len(d)); co=[]
    if kind=='repeats':
        own,nown=past(d,10,5,strict='known'); g=d.gap.values>=60; co,sh=line('v12 centre',[own*~g,own*g,I]); sh=sh.copy(); d['own']=own; d['nown']=nown
    e1=d.e.values-sh; w=d.w.values; x=np.clip(np.abs(e1)/w,0,4); x=x/x[tr].mean()
    r50,n50=record(d,x,50,20,['player']); rz,_=record(d,x,20,10,['player','size']); rt=np.where(d.no30.fillna(0)>1,far(d.len30.values)*.5**((d.no30.fillna(999).values-1)/3),0.)
    th,g_=scale([r50,rz,I,rt],x,tr,t)
    if kind=='first tries': g_=np.where((d.k.values<5)|(d.difficulty.fillna(1).values>=1.25),np.maximum(g_,1),g_)
    qn=cal(q0*g_[:,None],e1,tr); qo=cal(q0,d.e.values,tr); qm=cal(q0,e1,tr)
    d['e1']=e1; d['sh']=sh; d['rec']=r50; d['nrec']=n50; d['g']=g_; d['far']=I
    return d,co,th,q0,qo,qm,qn
if __name__=='__main__':
    cut=sys.argv[1]
    for kind,f in(('first tries','F'),('repeats','R')):
        d,co,th,q0,qo,qm,qn=build(pd.read_pickle(L+f'{f}-{cut}.pkl'),kind,cut); te=d.te.values; e0,e1=d.e.values,d.e1.values; y=d.y.values
        print(f'\n######## {cut} {kind}: test {te.sum()}, centre coef {np.round(co,3)}, width theta {np.round(th,3)}, factor 5/50/95 % {np.round(np.quantile(d.g[te],[.05,.5,.95]),2)}')
        rng=np.random.default_rng(1); pid=pd.factorize(d.player.values[te])[0]; K=pid.max()+1; B=[np.bincount(rng.integers(0,K,K),minlength=K) for _ in range(300)]
        P=[pin(e0,qo)[te],pin(e1,qm)[te],pin(e1,qn)[te]]; M=[np.abs(e0)[te],np.abs(e1)[te]]
        def cmp(a,b,m):
            A=np.bincount(pid[m],a[m],K); C=np.bincount(pid[m],b[m],K); bs=[100*((c@C)/(c@A)-1) for c in B if c@A>0]; return f'{100*(C.sum()/A.sum()-1):+5.2f}% [{np.percentile(bs,2.5):+.2f},{np.percentile(bs,97.5):+.2f}]'
        i=d.idle.fillna(0).values; n=np.bincount(pid)
        S={'all':te>-1,'idle <=7':i<=7,'idle 8-30':(i>7)&(i<=30),'idle 31-60':(i>30)&(i<=60),'idle 61+':i>60,'result 2-5 after a 30+ day break':(d.no30.values>=2)&(d.no30.values<=5),'result 6-10 after it':(d.no30.values>=6)&(d.no30.values<=10)}
        if kind=='repeats': G=d.gap.values; S.update({'2nd tries':d.n.values==1,'gap <30':G<30,'gap 30-59':(G>=30)&(G<60),'gap 60-179':(G>=60)&(G<180),'gap 180-364':(G>=180)&(G<365),'gap 1-2 y':(G>=365)&(G<730),'gap 2 y+':G>=730,'gap 60+ and active':(G>=60)&(i<=7),'gap 60+ and away 30+':(G>=60)&(i>30)})
        S.update({'300+ pieces':d.pieces.values>=300,'under 5 earlier':d.nrec.values<5})
        for k,m in S.items():
            m=m&te; mm=m[te]
            if m.sum()>=40: print(f'  {k:32s} n {m.sum():6d} miss {cmp(M[0],M[1],mm) if kind=="repeats" else "":28s} signed {100*np.median(e0[m]):+.1f}>{100*np.median(e1[m]):+.1f}  ranges {cmp(P[0],P[2],mm)} (width part {cmp(P[1],P[2],mm)})  50/80 {hit(e0,q0,m)} > {hit(e1,qn,m)}  width {100*((qn[:,3]-qn[:,0])[m].mean()/(q0[:,3]-q0[:,0])[m].mean()-1):+.0f}%')
        # per player
        for lab,e,q in(('today',e0,q0),('v12',e1,qn)):
            c=np.bincount(pid,((e>=q[:,0])&(e<=q[:,3]))[te])/n; c=c[n>=20]; r=np.exp(q[:,3])-np.exp(q[:,0]); wd=np.where(r<=.3,0,np.where(r<=.55,1,2)); s=' '.join(f'{nm} {100*((wd==k)&te).sum()/te.sum():.1f}% (80 holds {100*((e>=q[:,0])&(e<=q[:,3]))[(wd==k)&te].mean():.0f}, within 10 % {100*(np.abs(e)[(wd==k)&te]<=np.log(1.1)).mean():.0f})' for k,nm in enumerate(('quite sure','fairly sure','rough')) if ((wd==k)&te).sum()>30)
            print(f'  {lab:6s} players with 20+: 80 % range holds under 65 % of the time for {100*(c<.65).mean():.1f}%, sd {100*c.std():.1f}; words: {s}')
        m=te&(d.nrec.values>=5); qt=pd.qcut(d.rec[m],5,labels=False).values; ix=np.flatnonzero(m); print('  coverage by own record quintile (closest first): today',' '.join(hit(e0,q0,ix[qt==k]) for k in range(5)),' v12',' '.join(hit(e1,qn,ix[qt==k]) for k in range(5)))
        ins=pd.Series(((e0>=q0[:,1])&(e0<=q0[:,2])).astype(int)).groupby(d.player.values).transform(lambda v:v.shift().rolling(5).sum()).values; s5=te&(ins==5); print(f'  right after 5 in the likely range: n {s5.sum()} today {hit(e0,q0,s5)} v12 {hit(e1,qn,s5)}')
        if kind=='first tries':
            for nm,m in(('k=0, close record',(d.k==0)&(d.rec<-.05)),('k=0',d.k==0),('very hard',d.difficulty>=1.3),('very hard, close record',(d.difficulty>=1.3)&(d.rec<-.05))): m=m.values&te; print(f'  {nm}: n {m.sum()} today {hit(e0,q0,m)} v12 {hit(e1,qn,m)}')
        if kind=='repeats':
            one=(d.n==1).values&te; p0=d.p.values; p1=p0+d.sh.values; t1=d['first'].values
            for nm,p in(('v10',np.log(d.v10.values)),('v11',p0),('v12',p1)):
                x=one&(p>t1)&(d.pieces.values>=300); print(f'  {nm}: 2nd tries (300+) said slower than the 1st: {x.sum()} of {(one&(d.pieces.values>=300)).sum()} ({100*x.sum()/(one&(d.pieces.values>=300)).sum():.2f}%), of those really slower {100*(y[x]>t1[x]).mean() if x.sum() else 0:.0f}%, signed {100*np.median((y-p)[x]) if x.sum() else 0:+.1f}%')
            x=one&(p1>t1); c=np.where(x,t1,p1); print(f'  v12 + cap at the 1st time: affected {x.sum()}, miss there {100*(np.abs(y-c)[x].mean()/np.abs(y-p1)[x].mean()-1) if x.sum() else 0:+.1f}%')
        d.to_pickle(L+f'V-{f}-{cut}.pkl')
