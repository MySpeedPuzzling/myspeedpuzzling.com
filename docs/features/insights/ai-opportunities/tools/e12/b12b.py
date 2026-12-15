"""E12 B2-4: coverage by record, streaks, unusual puzzles, direction, the words. python b12b.py <cut> (after b12.py)"""
import sys; from c12 import *
cut=sys.argv[1]; d=pd.read_pickle(L+f'b-{cut}.pkl'); ee=d.e.values; te=d.te.values
o=d[['b0','b1','b2','b3']].values; n=d[['n0','n1','n2','n3']].values
def cov(q,m): return '%.0f/%.0f'%(100*((ee>=q[:,1])&(ee<=q[:,2]))[m].mean(),100*((ee>=q[:,0])&(ee<=q[:,3]))[m].mean())
def row(nm,m):
    if m.sum()>=60: print(f'  {nm:44s} n {m.sum():6d}  50/80 today {cov(o,m)} -> personal {cov(n,m)}   width {100*((n[:,3]-n[:,0])[m].mean()/(o[:,3]-o[:,0])[m].mean()-1):+.0f}%  typical miss {100*np.median(np.abs(ee[m])):.1f}%')
pl=d.player.values
for s,nm in(('f','first tries'),('r','repeats')):
    S=(d.s==s).values; print('\n==',nm); row('all',S&te)
    m=S&te&(d.nrec.values>=3); q=np.full(len(d),-1); q[m]=pd.qcut(d.rec[m],5,labels=False)
    for i in range(5): row(f'record quintile {i+1} (1 = closest)',q==i)
    row('under 3 earlier results',S&te&(d.nrec.values<3))
    # lucky streak: the last 5 / 8 of the kind each within half the typical miss ... all inside the 50 % range
    g=d[S]; ins=((g.e>=g.q_l50)&(g.e<=g.q_h50)).astype(int); r5=ins.groupby(g.player).transform(lambda x:x.shift().rolling(5).sum()); r8=ins.groupby(g.player).transform(lambda x:x.shift().rolling(8).sum()); rx=ins.groupby(g.player).transform(lambda x:x.shift().rolling(5).sum())
    L5=np.zeros(len(d),bool); L5[g.index]=(r5==5).values; L8=np.zeros(len(d),bool); L8[g.index]=(r8==8).values; N5=np.zeros(len(d),bool); N5[g.index]=(rx==0).values
    row('right after 5 in the likely range',L5&te); row('right after 8 in the likely range',L8&te); row('right after 5 outside it',N5&te)
    cl=(g.x<.5).astype(int).groupby(g.player).transform(lambda x:x.shift().rolling(5).sum()); C=np.zeros(len(d),bool); C[g.index]=(cl==5).values; row('right after 5 very close ones',C&te)
    if s=='f':
        A=np.zeros(len(d),bool); k=d.k.values
        row('nobody solved it yet (k = 0)',S&te&(k==0)); row('k 1-4',S&te&(k>0)&(k<5))
        hard=d.difficulty.values; row('very hard (difficulty >= 1.3)',S&te&(hard>=1.3)); row('very easy (<= 0.75)',S&te&(hard<=.75))
        us=d[S].groupby('player')['size'].transform(lambda x: x.mode().iat[0]); U=np.zeros(len(d),bool); U[us.index]=(d['size'][us.index]!=us).values; row('not their usual size',S&te&U); row('... with a close record (quintile 1-2)',S&te&U&np.isin(q,[0,1])); row('k = 0 with a close record',S&te&(k==0)&np.isin(q,[0,1])); row('very hard with a close record',S&te&(hard>=1.3)&np.isin(q,[0,1]))
    else:
        for b in GAPS: row('gap '+b,S&te&(gapb(d.gap.fillna(0).values)==b))
        row('gap 60+ with a close record',S&te&(d.gap.fillna(0).values>=60)&np.isin(q,[0,1]))
print('\n== 4. the words (80 % range / time, raw): share of results, 80 % range holds, typical miss, within 10 %')
for s,nm in(('f','first tries'),('r','repeats')):
    m=te&(d.s==s).values
    for lab,q in(('today',d[['q_l80','q_l50','q_h50','q_h80']].values),('personal',n)):
        rw=np.exp(q[:,3])-np.exp(q[:,0]); w=np.select([rw<=.30,rw<=.55],['quite sure','fairly sure'],'rough')
        for k in('quite sure','fairly sure','rough'):
            x=m&(w==k); 
            if x.sum(): print(f'  {nm:12s}{lab:9s}{k:12s} {100*x.sum()/m.sum():5.1f}%  80 holds {100*((ee>=q[:,0])&(ee<=q[:,3]))[x].mean():.0f}  50 holds {100*((ee>=q[:,1])&(ee<=q[:,2]))[x].mean():.0f}  median miss {100*np.median(np.abs(ee[x])):.1f}%  within 10 %: {100*(np.abs(ee[x])<=np.log(1.1)).mean():.0f}%  mean range {100*rw[x].mean():.0f}%')
print('\n== 3. direction: the mean signed miss of the last results against the next one')
def mean_before(g,c,N): return g.groupby('player')[c].transform(lambda x:x.shift().rolling(N,min_periods=1).sum()),g.groupby('player')[c].transform(lambda x:x.shift().rolling(N,min_periods=1).count())
for s,nm in(('f','first tries'),('r','repeats')):
    g=d[d.s==s].copy(); g['c']=g.e.clip(-.5,.5)
    for N in(5,10,20,50):
        S_,C_=mean_before(g,'c',N)
        for K in(5,20):
            v=(S_/(C_+K)).fillna(0).values; tr=g.tr.values; t=g.te.values; b=np.sum(v[tr]*g.c.values[tr])/np.sum(v[tr]**2); e0=np.abs(g.e.values[t]).mean(); e1=np.abs(g.e.values[t]-b*v[t]).mean(); print(f'  {nm:12s} last {N:2d} k{K:2d}: coefficient {b:+.2f}  typical miss {100*(e1/e0-1):+.2f}%  corr {np.corrcoef(v[t],g.e.values[t])[0,1]:+.3f}')
print('\n== 4b. an honest number for a player: the typical (median) miss of their last 10 predictions')
for s,nm in(('f','first tries'),('r','repeats'),(None,'both')):
    g=d[(d.s==s)|(s is None)].copy(); g['ab']=np.abs(np.expm1(g.e)); g=g[g.te|g.tr]
    last=g.groupby('player').ab.apply(lambda x: pd.Series([x.iloc[-20:-10].median(),x.iloc[-10:].median(),len(x)])).unstack(); al=g.groupby('player').ngroups; m=last[2]>=20
    print(f'  {nm:12s} players {al}, with 10+ results {int((last[2]>=10).sum())}, 20+ {int(m.sum())}; last-10 median miss: 10/50/90 % of players {np.round(100*last[1][last[2]>=10].quantile([.1,.5,.9]).values,1)}; same number on the 10 before: rho {last[0][m].corr(last[1][m],method="spearman"):.2f}, median change {100*(last[0]-last[1])[m].abs().median():.1f} points')
