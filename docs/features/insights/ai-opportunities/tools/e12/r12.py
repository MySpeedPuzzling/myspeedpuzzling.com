"""E12 reporting over the three test windows together (they do not overlap), nothing chosen here. python r12.py"""
from v12 import *
CU=['2026-03-01','2026-06-01','2026-09-01']; rng=np.random.default_rng(6)
for kind,f in(('first tries','F'),('repeats','R')):
    z=[]
    for c in CU:
        d=pd.read_pickle(L+f'V-{f}-{c}.pkl'); tr=d.tr.values; q0=d[['q_l80','q_l50','q_h50','q_h80']].values; qn=cal(q0*d.g.values[:,None],d.e1.values,tr); d[['a0','a1','a2','a3']]=q0; d[['n0','n1','n2','n3']]=qn
        if kind=='repeats':
            ln=boot(d,'',c,show=False); g=d.gap.values>=60; _,s=ln('',[d.own.values*~g,d.own.values*g]); d['eo']=d.e-s; _,s=ln('',[d.far.values]); d['ei']=d.e-s
        z.append(d[d.te])
    d=pd.concat(z).reset_index(drop=True); pid=pd.factorize(d.player)[0]; K=pid.max()+1; B=[np.bincount(rng.integers(0,K,K),minlength=K) for _ in range(400)]
    def ci(a,b,m): A=np.bincount(pid[m],np.abs(d[a].values[m]),K); C=np.bincount(pid[m],np.abs(d[b].values[m]),K); s=[100*((c@C)/(c@A)-1) for c in B]; return f'{100*(C.sum()/A.sum()-1):+.1f}% [{np.percentile(s,2.5):+.1f},{np.percentile(s,97.5):+.1f}]'
    print('\n#####',kind,len(d)); i=d.ki.fillna(0).values
    for nm,m in(('all',i>-1),('away <=7 d',i<=7),('8-14',(i>7)&(i<=14)),('15-30',(i>14)&(i<=30)),('31-60',(i>30)&(i<=60)),('61-120',(i>60)&(i<=120)),('121+',i>120),('31+',i>30),('result 2-3 after 30+ d',(d.no30>=2).values&(d.no30<=3).values),('result 4-5',(d.no30>=4).values&(d.no30<=5).values),('6-10',(d.no30>=6).values&(d.no30<=10).values)):
        e=d.e.values; e1=d.e1.values; a=d[['a0','a1','a2','a3']].values; n=d[['n0','n1','n2','n3']].values
        x=f'  {nm:24s} n {m.sum():6d} ({100*m.mean():.1f}%) signed {100*np.median(e[m]):+.1f} > {100*np.median(e1[m]):+.1f}  typical miss {100*np.median(np.abs(e[m])):.1f}%  50/80 {hit(e,a,m)} > {hit(e1,n,m)}  width {100*((n[:,3]-n[:,0])[m].mean()/(a[:,3]-a[:,0])[m].mean()-1):+.0f}%'
        if kind=='repeats': x+=f'  miss: idle alone {ci("e","ei",m)}, own alone {ci("e","eo",m)}, idle on top of own {ci("eo","e1",m)}'
        print(x)
print('\n##### how stable is a number about the player themselves (first tries and repeats together, window and test of 2026-09-01)')
d=pd.concat([pd.read_pickle(L+f'V-{f}-2026-09-01.pkl')[['player','solved','tracked','e','q_l80','q_h80','q_l50','q_h50','te','tr']] for f in 'FR']).query('te or tr').sort_values(['player','solved','tracked']); d['a']=np.abs(np.expm1(d.e)); d['h']=((d.e>=d.q_l80)&(d.e<=d.q_h80))*1.; d['ten']=(d.a<=.1)*1.; G=[x for _,x in d.groupby('player')]; print('  players with a prediction',len(G),{n:sum(len(x)>=n for x in G) for n in(5,10,20,30,50,100)})
for N in(10,20,30,50):
    P=[(x.a.values[-2*N:-N],x.a.values[-N:],x.ten.values[-2*N:-N],x.ten.values[-N:],x.h.values[-2*N:-N],x.h.values[-N:]) for x in G if len(x)>=2*N]; m=np.array([[np.median(p[0]),np.median(p[1]),p[2].mean(),p[3].mean(),p[4].mean(),p[5].mean()] for p in P]); c=lambda a,b: pd.Series(m[:,a]).corr(pd.Series(m[:,b]),method='spearman')
    print(f'  last {N}: players {len(P)}; typical miss 10/50/90 % of players {np.round(100*np.quantile(m[:,1],[.1,.5,.9]),1)}, against the {N} before: rho {c(0,1):.2f}, median change {100*np.median(np.abs(m[:,0]-m[:,1])):.1f} points | share within 10 %: rho {c(2,3):.2f}, median {100*np.median(m[:,3]):.0f}% | share inside the 80 % range: rho {c(4,5):.2f}')
print('\n##### really slower than the first time, 2nd tries of 300+ pieces, the three test windows')
z=pd.concat([pd.read_pickle(L+f'V-R-{c}.pkl').query('te') for c in CU]); z=z[(z.n==1)&(z.pieces>=300)]; z['g']=gapb(z.gap)
for nm,d in(('all',z),('after a marked first try',z[z.fa1.astype(bool)])): print(f'  {nm}: '+', '.join(f'{g} {100*(x.y>x["first"]).mean():.1f}% (n {len(x)})' for g,x in d.groupby('g')))
