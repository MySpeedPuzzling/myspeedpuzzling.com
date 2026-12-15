"""E12 B3: is the player's own recent miss of the SHOWN model real? Variants that close every door a leak could use. python o12.py <cut>"""
import sys; from c12 import *; from m12lib import hub,boot
cut=sys.argv[1] if len(sys.argv)>1 else None
def past(d,h,K,keys=None,strict='row',clip=.4,other=None):
    """strict: row = strictly before in (solved, tracked); day = from earlier calendar days only; known = earlier days and recorded before this one;
    puzzle = known and never from the same puzzle"""
    v=d.e.clip(-clip,clip).values; day=np.floor(d.solved.values/86400); trk=d.tracked.values; pz=pd.factorize(d.puzzle)[0]; o=np.zeros(len(d)); n=np.zeros(len(d)); f=.5**(1/h); L_=int(6*h)+1
    for _,ix in d.groupby('player' if keys is None else keys,sort=False).indices.items():
        ix=np.sort(ix)
        for a,i in enumerate(ix):
            q=ix[max(0,a-L_-40):a]
            if strict!='row': q=q[day[q]<day[i]]
            if strict in('known','puzzle'): q=q[trk[q]<=trk[i]]
            if strict=='puzzle': q=q[pz[q]!=pz[i]]
            q=q[-L_:]
            if len(q)==0: continue
            w=f**np.arange(len(q)-1,-1,-1); o[i]=(w@v[q])/(w.sum()+K); n[i]=len(q)
    return o,n
if __name__=='__main__':
    for nm,d in(('FIRST TRIES on v7',pd.read_pickle(L+f'F-{cut}.pkl')),('REPEATS on v11',pd.read_pickle(L+f'R-{cut}.pkl'))):
        line=boot(d,nm,cut); T={}
        for s in('row','day','known','puzzle'):
            for h,K in((3,5),(10,5),(20,10)) if s in('row','known') else ((10,5),): T[f'own misses ~{h}, {s}']=[past(d,h,K,strict=s)[0]]
        T['own ~10 known + same size ~10']=[T['own misses ~10, known'][0],past(d,10,5,keys=['player','size'],strict='known')[0]]
        if 'bias' in d:
            T["v10's bias again"]=[d.bias.values]; T["v10's bias + long again"]=[d.bias.values,d.long_miss.values]; T["v10's bias + own ~10 known"]=[d.bias.values,T['own misses ~10, known'][0]]
            R10=d.assign(e=d.y-np.log(d.v10)); g=d.gap.values>=60; k=T['own misses ~10, known'][0]; T['own ~10 known, by gap 60+']=[k*~g,k*g]
            z=np.where(g,0,0.); lg=d.assign(e=np.where(g,d.e,np.nan)); 
        n=past(d,10,5,strict='known')[1]; S={'under 5 own':n<5,'5-19 own':(n>=5)&(n<20),'20+ own':n>=20}
        if 'gap' in d: S.update({'2nd try':(d.n==1).values,'gap <30':d.gap.values<30,'gap 60+':d.gap.values>=60})
        for k,X in T.items(): line(k,X,S)
