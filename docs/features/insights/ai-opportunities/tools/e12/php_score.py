import sys,os; sys.path.insert(0,'/Users/janmikes/www/speedpuzzling.cz/.claude/worktrees/v12-own-benchmark/docs/features/insights/ai-opportunities/tools/e12')
from c12 import *
Q=np.array([.1,.25,.75,.9]); cut=sys.argv[1]; tag=sys.argv[2] if len(sys.argv)>2 else ''; full=tag==''
def cal(q,e,tr):
    o=q.copy()
    for j in range(4): o[:,j]=q[:,j]*np.quantile(e[tr]/q[tr,j],Q[j] if j>=2 else 1-Q[j])
    return o
pin=lambda y,q:np.maximum(Q*(y[:,None]-q),(Q-1)*(y[:,None]-q)).mean(1)
hit=lambda y,q,m:'%.0f/%.0f'%(100*((y>=q[:,1])&(y<=q[:,2]))[m].mean(),100*((y>=q[:,0])&(y<=q[:,3]))[m].mean())
for kind,f,b in(('first-tries','F','v7'),('repeats','R','v11')):
    V=pd.read_pickle(L+f'V-{f}-{cut}.pkl'); p=pd.read_csv(L+f'php-{kind}-{cut}{tag}.csv')
    k=['player','puzzle','solved','tracked']; d=V.drop(columns=[c for c in('own','record','away','returning','v12') if c in V]).merge(p.drop_duplicates(k),on=k)
    if full and 'own' in V: print('   feature corr own %.4f'%np.corrcoef(V.own,V[k].merge(p.drop_duplicates(k),on=k).own)[0,1])
    if full: print(f'   rows {len(d)}/{len(V)} record corr %.4f max diff %.3f; away corr %.4f'%(np.corrcoef(d.rec,d.record)[0,1],np.abs(d.rec-d.record).max(),np.corrcoef(d.far,d.away)[0,1]))
    y=d.y.values; te=d.te.values; tr=d.tr.values; P=np.log(d.v12.values); q0=np.log(d[[b+'_l80',b+'_l50',b+'_h50',b+'_h80']].values); q1=np.log(d[['v12_l80','v12_l50','v12_h50','v12_h80']].values); p0=np.log(d[b].values)
    qo=p0[:,None]+cal(q0-p0[:,None],y-p0,tr); pid=pd.factorize(d.player)[0]; K=pid.max()+1; rng=np.random.default_rng(1); B=[np.bincount(rng.integers(0,K,K),minlength=K) for _ in range(200)]
    def cmp(a,c,m):
        A=np.bincount(pid[m],a[m],K);C=np.bincount(pid[m],c[m],K); bs=[100*((x@C)/(x@A)-1) for x in B]; return f'{100*(C.sum()/A.sum()-1):+.2f}% [{np.percentile(bs,2.5):+.2f},{np.percentile(bs,97.5):+.2f}]'
    i=d.ki.fillna(0).values; S={'all':te}
    if kind=='repeats': S.update({'gap60+ active':te&(d.gap>=60).values&(i<=7),'away 31+':te&(i>30)})
    else: S.update({'away 31+':te&(i>30)})
    if full:
        S['1-5 after break']=te&(d.no30>=2).values&(d.no30<=5).values
        if kind=='first-tries':
            S['hard+close']=te&(d.difficulty>=1.3).values&(d.rec<-.05).values; S['k=0+close']=te&(d.k==0).values&(d.rec<-.05).values
    c0=p0; print(f'{cut}{tag} {kind}')
    for n,m in S.items(): print(f'  {n:16s} n {m.sum():6d} miss {cmp(np.abs(y-c0),np.abs(y-P),m)} ranges vs base {cmp(pin(y,q0),pin(y,q1),m)} vs recal base {cmp(pin(y,qo),pin(y,q1),m)} hold {hit(y,q0,m)} > {hit(y,q1,m)}')
    if full:
        g=pd.DataFrame(dict(p=pid,a=(y>=q0[:,0])&(y<=q0[:,3]),b=(y>=q1[:,0])&(y<=q1[:,3])))[te].groupby('p').agg(['mean','size']); g=g[g[('a','size')]>=20]; print('  players 20+ under 65%%: %.1f > %.1f'%(100*(g[('a','mean')]<.65).mean(),100*(g[('b','mean')]<.65).mean()))
        # hindsight: rows whose own history (last 10 results of the kind) is wholly after the cut
        d['after']=d.solved>=ts(cut); d['nafter']=d.groupby('player').after.cumsum()-d.after; a=d.solved.values>=ts(cut); h=a&(d.nafter.values>=30); h2=a&(d.nafter.values<5)
        for n,m in(('history honest (30+ after the cut)',h),('history in sample (<5 after)',h2)): print(f'  {n}: n {m.sum()} miss {cmp(np.abs(y-c0),np.abs(y-P),m)} ranges {cmp(pin(y,q0),pin(y,q1),m)}')
