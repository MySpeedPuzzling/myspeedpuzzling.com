"""E12 checks before the freeze: global drift, feedback (own misses of v12 itself), width guards. python d12.py <cut>"""
import sys; from v12 import *
cut=sys.argv[1]; R=pd.read_pickle(L+f'R-{cut}.pkl'); R=R[R.q_h80>R.q_l80].reset_index(drop=True)
day=np.floor(R.solved.values/86400).astype(int); g=R.gap.values>=60; I=far(R.idle_known.fillna(R.idle).values)
# trailing global median of v11's miss by gap group, 28 days strictly before
def drift(e):
    o=np.zeros(len(R))
    for m in(g,~g):
        u=np.unique(day[m]); s=pd.Series(e[m]).groupby(day[m]).apply(np.array); med={}
        for D in u: a=[s[x] for x in range(D-28,D) if x in s.index]; med[D]=np.median(np.concatenate(a)) if a else 0.
        o[m]=[med[D] for D in day[m]]
    return o
own,_=past(R,10,5,strict='known'); dr=drift(R.e.values); te=R.te.values; c0=ts(cut)
S={'gap <60':~g,'gap 60+':g,'first 30 days after the cut':R.solved.values<c0+30*86400,'31-60 days':(R.solved.values>=c0+30*86400)&(R.solved.values<c0+60*86400),'later':R.solved.values>=c0+60*86400}
ln=boot(R,'repeats: the term as it is',cut); b,s=ln('own misses of v11 + idle',[own*~g,own*g,I],S)
R2=R.assign(e=R.e-dr); own2,_=past(R2,10,5,strict='known'); ln=boot(R2,'repeats, both sides freed of the global drift (28-day trailing median per gap group)',cut); ln('own + idle, drift-free',[own2*~g,own2*g,I],S)
# feedback: the player's record is the miss of the corrected centre itself, replayed in time order with fixed weights
v=np.column_stack([own*~g,own*g,I]); e11=R.e.values; trk=R.tracked.values
def replay(b1,b2,c,a):
    ec=np.zeros(len(R)); ow=np.zeros(len(R)); f=.5**.1
    for _,ix in R.groupby('player',sort=False).indices.items():
        ix=np.sort(ix)
        for k,i in enumerate(ix):
            q=ix[max(0,k-101):k]; q=q[(day[q]<day[i])&(trk[q]<=trk[i])][-61:]
            if len(q): w=f**np.arange(len(q)-1,-1,-1); ow[i]=(w@np.clip(ec[q],-.4,.4))/(w.sum()+5)
            ec[i]=e11[i]-a-(b2 if g[i] else b1)*ow[i]-c*I[i]
    return ow,ec
print('-- feedback: own misses counted on v12 itself'); ml=lambda e,m:100*(np.abs(e)[m].mean()/np.abs(e11)[m].mean()-1)
B=b.copy()
for it in range(4):
    ow,ec=replay(B[1],B[2],B[3],B[0]); print(f'  round {it}: weights {np.round(B,3)} miss all {ml(ec,te):+.2f}% gap<60 {ml(ec,te&~g):+.2f}% gap 60+ {ml(ec,te&g):+.2f}%'); ln=boot(R,'',cut,show=False); B,_=ln('',[ow*~g,ow*g,I])
for b1,b2 in((1,1),(1.5,1.5),(1,2)): ow,ec=replay(b1,b2,B[3],0.); print(f'  fixed {b1}/{b2}: all {ml(ec,te):+.2f}% gap 60+ {ml(ec,te&g):+.2f}%')
# own misses split by the kind of gap they came from
def past_by(m):
    d=R.copy(); d['e']=np.where(m,d.e,0.); s,_=past(d,10,5,strict='known'); return s
ln=boot(R,'which of the own misses carry it',cut); a_,b_=past_by(g),past_by(~g)
ln('from long gaps / from short gaps, crossed',[a_*~g,b_*~g,a_*g,b_*g,I],{'gap <60':~g,'gap 60+':g})
# width guards
for kind,f in(('first tries','F'),('repeats','R')):
    d,co,th,q0,qo,qm,qn=build(pd.read_pickle(L+f'{f}-{cut}.pkl'),kind,cut); t=d.te.values; tr=d.tr.values; e1=d.e1.values; G0=d.g.values
    od=(d.k.values<5)|(d.difficulty.fillna(1).values>=1.25) if kind=='first tries' else (d.gap.values>=60)&(d.idle.fillna(0).values>30)
    us=d.groupby('player')['size'].transform(lambda x:x.mode().iat[0]).values!=d['size'].values if kind=='first tries' else np.zeros(len(d),bool)
    print(f'\n-- width guards, {kind}')
    for nm,G in(('none',G0),('never under 1',np.maximum(G0,1)),('not under .95',np.maximum(G0,.95)),('not under 1 when unusual',np.where(od,np.maximum(G0,1),G0)),('... or not their usual size',np.where(od|us,np.maximum(G0,1),G0)),('narrowing halved',np.where(G0<1,G0**.5,G0))):
        q=cal(q0*G[:,None],e1,tr); cl=d.rec.values<-.05; P=pin(e1,q)[t].mean()/pin(e1,qm)[t].mean()-1; c=pd.Series(((e1>=q[:,0])&(e1<=q[:,3]))[t]).groupby(d.player.values[t]).agg(['mean','size']); c=c['mean'][c['size']>=20]
        x=[('all',t),('unusual',t&od),('unusual, close record',t&od&cl),('close record',t&cl),('record far',t&(d.rec.values>.05))]
        if kind=='first tries': x+=[('k=0 close',t&cl&(d.k.values==0)),('very hard close',t&cl&(d.difficulty.values>=1.3))]
        print(f'  {nm:30s} ranges {100*P:+.2f}% players <65: {100*(c<.65).mean():.1f}% sd {100*c.std():.1f} | '+' '.join(f'{a} {hit(e1,q,m)} (n {m.sum()})' for a,m in x))
