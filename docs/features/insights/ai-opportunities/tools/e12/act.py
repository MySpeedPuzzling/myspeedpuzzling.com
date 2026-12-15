"""E12 C: breaks from puzzling altogether. Adds to every row, strictly before its solve: idle = days since the last DAY with any
result the player took part in; since = results days after the last break of 30+ / 60+ days and that break's length; rate = active
days per week during the puzzle's gap / the last 90 days. `known` = the same from results recorded before this one was."""
from c12 import *
def activity():
    a=pd.read_csv(L+'activity.csv'); a['day']=np.floor(a.solved/86400).astype(int); a['trk']=a.tracked/86400
    return a
def add(d,a):
    A={}
    for p,x in a.groupby('player'):
        u=np.unique(x.day.values); A[p]=(u,x.day.values,x.trk.values)
    D=np.floor(d.solved.values/86400).astype(int); T=d.tracked.values/86400; n=len(d); O={k:np.full(n,np.nan) for k in('idle','idle_known','back','blen','back60','blen60','r90','rgap','adays')}
    for p,ix in d.groupby('player').indices.items():
        u,dd,tt=A.get(p,(np.array([],int),)*3)
        if len(u)==0: continue
        gaps=np.diff(u)                                    # gaps between active days
        b30=np.flatnonzero(gaps>=30)+1; b60=np.flatnonzero(gaps>=60)+1   # index of the first active day after a break
        for i in ix:
            j=np.searchsorted(u,D[i])                      # active days strictly before this day
            O['adays'][i]=j
            if j==0: continue
            O['idle'][i]=D[i]-u[j-1]
            k=(dd<D[i])&(tt<=T[i]); O['idle_known'][i]=D[i]-dd[k].max() if k.any() else np.nan
            for b,bn,ln in((b30,'back','blen'),(b60,'back60','blen60')):
                q=np.searchsorted(b,j,side='right')        # the last break that ended on or before this day
                if q>0: O[bn][i]=j-b[q-1]; O[ln][i]=gaps[b[q-1]-1]   # 0 = the first day back
            O['r90'][i]=j-np.searchsorted(u,D[i]-90)
            if 'gap' in d and d.gap.values[i]>0: O['rgap'][i]=(j-np.searchsorted(u,D[i]-d.gap.values[i],side='right'))/max(d.gap.values[i],1)*7
    for k,v in O.items(): d[k]=v
    # the day itself counts as back when a longer idle precedes it: back = 0 means idle = blen
    return d
_A={}
def back(d):
    """known then: days since the last active day; the result's number since the last break of 30+ / 60+ days (1 = the first one back)"""
    if not _A:
        for p,x in activity().sort_values(['player','day','trk']).groupby('player'): _A[p]=(x.day.values,x.trk.values)
    D=np.floor(d.solved.values/86400).astype(int); T=d.tracked.values/86400; o={k:np.full(len(d),np.nan) for k in('ki','no30','no60','len30','len60')}
    for p,ix in d.groupby('player').indices.items():
        dd,tt=_A[p]
        for i in ix:
            m=(tt<=T[i])&((dd<D[i])|((dd==D[i])&(tt<T[i]))); q=dd[m]; e=q[q<D[i]]
            if len(e)==0: continue
            o['ki'][i]=D[i]-e[-1]; s=np.r_[q,D[i]]; gp=np.diff(s)
            for b in(30,60):
                j=np.flatnonzero(gp>=b)
                if len(j): o[f'no{b}'][i]=len(s)-1-j[-1]; o[f'len{b}'][i]=gp[j[-1]]
    for k,v in o.items(): d[k]=v
    return d
