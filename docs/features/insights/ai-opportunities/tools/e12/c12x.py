"""E12 C: the two breaks side by side. python c12x.py <cut> ...   (rows of the window and the test of every cut given; a result once)"""
import sys; from act import *; from m12lib import hub
def load(f):
    z=[]
    for c in sys.argv[1:]: d=pd.read_pickle(L+f'{f}-{c}.pkl'); d['x']=d.e.abs()/d.w; d['x']/=d.x[d.tr].mean(); d['cut']=c; z.append(d[d.tr|d.te])
    d=pd.concat(z).sort_values('te',ascending=False).drop_duplicates(['player','puzzle','solved','tracked']); return back(d.reset_index(drop=True))
F,R=load('F'),load('R')
def tab(d,by,nm,late=False):
    g=d.groupby(by,observed=True); cl=d.e.clip(-.4,.4); t=pd.DataFrame(dict(n=g.size(),players=g.player.nunique(),signed=100*g.e.median(),mean=100*cl.groupby(d[by],observed=True).mean(),se=100*cl.groupby(d[by],observed=True).std()/g.size()**.5,miss=100*g.e.apply(lambda v:v.abs().mean()),width=g.x.mean(),in80=100*((d.e>=d.q_l80)&(d.e<=d.q_h80)).groupby(d[by],observed=True).mean())); print('\n--',nm); print(t.round(2).to_string())
IB=[-1,7,14,21,30,45,60,90,180,9999]; IL=['<=7','8-14','15-21','22-30','31-45','46-60','61-90','91-180','181+']; NB=[0,1,2,3,5,10,20,9999]; NL=['1st back','2nd','3rd','4-5th','6-10th','11-20th','later']
for d,nm in((F,'FIRST TRIES (v7)'),(R,'REPEATS (v11)')):
    print('\n#######',nm,len(d),'idle known then = idle in hindsight: %.3f; longer then: %.3f'%((d.ki==d.idle).mean(),(d.ki>d.idle).mean()))
    d['ib']=pd.cut(d.ki,IB,labels=IL); tab(d,'ib','days since any result (known then)'); ok=d.ki==d.idle; tab(d[ok&((d.tracked-d.solved)<2*86400)],'ib','the same, only results recorded within 2 days and with no later additions (no recording habit)')
    for b in(30,60): d['nb']=pd.cut(d[f'no{b}'],NB,labels=NL); tab(d,'nb',f'nth result after a break of {b}+ days from everything')
# ---- side by side: change against the last time, everything else equal
d=R[(R.pieces>=200)&R.n.ge(1)&R.ki.notna()].copy(); d['r']=(d.y-d['last']).clip(-.7,.7); hi=(d['last']-np.log(d['view'].fillna(d.statistical))).clip(-.6,.6)
s=solves(); G={k:v.values for k,v in s.groupby(['player_id','puzzle_id']).solved}
for w in(14,28): d[f'c{w}']=[int(((z:=G[(p,u)])<t).sum()-(z<t-w*86400).sum()) if (p,u) in G else 0 for p,u,t in zip(d.player,d.puzzle,d.solved)]
PG=[(0,3),(3,7),(14,30),(30,60),(60,120),(120,240),(240,365),(365,730),(730,9999)]; IG=[(8,15),(15,31),(31,61),(61,121),(121,241),(241,9999)]
nm=lambda a,b:f'{a}-{b-1} d' if b<9999 else f'{a}+ d'
def fit(extra,own):
    X={'one':np.ones(len(d)),'hi':hi,'hi+':hi.clip(lower=0),'n2':(d.n==2)*1.,'n3':(d.n==3)*1.,'n4-6':d.n.between(4,6)*1.,'n7+':(d.n>=7)*1.}
    if own is not None: X['own']=own
    for x in PG: X['puzzle '+nm(*x)]=((d.gap>=x[0])&(d.gap<x[1]))*1.
    for x in IG: X['overall '+nm(*x)]=((d.ki>=x[0])&(d.ki<x[1]))*1.
    X.update(extra); M=np.column_stack(list(X.values())); y=d.r.values; w=np.ones(len(d)); b=hub(M,y,w); rng=np.random.default_rng(3); pid=pd.factorize(d.player)[0]; K=pid.max()+1; ix=[np.array(v) for v in pd.Series(range(len(d))).groupby(pid).apply(list)]; bs=[]
    for _ in range(40): j=np.concatenate([ix[q] for q in rng.integers(0,K,K)]); bs.append(hub(M[j],y[j],w[j],10))
    return {k:(v,2*e,int(c)) for k,v,e,c in zip(X,b,np.std(bs,0),(M!=0).sum(0))}
def show(t,pre):
    for k,(v,e,c) in t.items():
        if k.startswith(pre): print(f'  {k:26s} n {c:6d}  {100*np.expm1(v):+5.1f}% +-{100*e:.1f}   {50*np.expm1(v):+5.1f} min on 50')
print('\n####### SIDE BY SIDE: effect on the time, everything else equal; reference = last solve of this puzzle 7-13 days ago, active in the last week;',len(d),'repeats of 200+ pieces'); t=fit({},None); show(t,('puzzle','overall'))
reg=d.gap.ge(0)&d.ki.le(7); print('-- both at once (away from everything, so from this puzzle too) = the two lines added; check on the rows themselves: change vs the last time, median');
for x in((30,60),(60,120),(120,240),(240,9999)):
    g=(d.gap>=x[0])&(d.gap<x[1]); p=g&reg; q=g&(d.ki>=.8*d.gap)
    if q.sum()>=25: print(f'  gap {nm(*x):10s} active n {p.sum():5d} {100*np.expm1(d.r[p].median()):+5.1f}% vs last (faster than last {100*(d.r[p]<0).mean():.0f}%) | away from everything n {q.sum():4d} {100*np.expm1(d.r[q].median()):+5.1f}% (faster {100*(d.r[q]<0).mean():.0f}%)')
print('-- close repetition on top of the recency of the last solve'); C={f'{k} solves within {w} d':(d[f'c{w}']==k)*1. for w in(28,) for k in(2,3)}; C['4+ solves within 28 d']=(d.c28>=4)*1.; t=fit(C,None); show(t,('2 solves','3 solves','4+ solves'))
C={f'{k} solves within 14 d':(d.c14==k)*1. for k in(2,3)}; C['4+ solves within 14 d']=(d.c14>=4)*1.; t=fit(C,None); show(t,('2 solves','3 solves','4+ solves'))
print('-- share faster than the last time: by how many solves lie within 28 days, at the same attempt number')
for n in(1,2,3,4,5):
    print(f'  attempt {n+1}: '+' | '.join(f'{k}{"+" if k==3 else ""} recent: {100*(d.r[m]<0).mean():.0f}% ({100*np.expm1(d.r[m].median()):+.1f}%, n {m.sum()})' for k in(0,1,2,3) if (m:=(d.n==n)&((d.c28==k) if k<3 else (d.c28>=3))).sum()>40))
