"""E12 C: what is there. python c12d.py <cut> [all]  (test rows; 'all' = window too)"""
import sys; from c12 import *
cut=sys.argv[1]; al=len(sys.argv)>2; R=pd.read_pickle(L+f'R-{cut}.pkl'); F=pd.read_pickle(L+f'F-{cut}.pkl')
IB=[-1,3,7,14,30,60,120,240,9999]; IL=['<=3','4-7','8-14','15-30','31-60','61-120','121-240','240+']
BB=[-1,0,1,2,5,10,20,9999]; BL=['first day back','2nd day','3rd','4-6th','7-11th','12-21st','later']
for nm,d in(('FIRST TRIES (v7)',F),('REPEATS (v11)',R)):
    d['x']=(d.e.abs()/d.w); d['x']/=d.x[d.tr].mean(); t=d[(d.te|d.tr) if al else d.te].copy(); t['ib']=pd.cut(t.idle,IB,labels=IL)
    agg=lambda x: pd.Series(dict(n=len(x),signed=100*x.e.median(),signed_mean=100*x.e.clip(-.5,.5).mean(),se=100*x.e.clip(-.5,.5).std()/max(len(x),1)**.5,miss=100*x.e.abs().mean(),rel=x.x.mean(),in50=100*((x.e>=x.q_l50)&(x.e<=x.q_h50)).mean(),in80=100*((x.e>=x.q_l80)&(x.e<=x.q_h80)).mean(),slow_end=100*(x.e>x.q_h80).mean(),fast_end=100*(x.e<x.q_l80).mean()))
    print('\n#####',cut,nm,len(t),'no earlier activity',int(t.idle.isna().sum()),'idle vs known-then equal %.3f'%(t.idle==t.idle_known).mean()); print('by idle'); print(t.groupby('ib',observed=True).apply(agg,include_groups=False).round(2).to_string())
    if 'gap' in t:
        t['gb']=pd.cut(t.gap,[-1,30,60,90,180,365,730,9999],labels=['<30','30-59','60-89','3-6m','6-12m','1-2y','2y+'])
        t['i3']=pd.cut(t.idle,[-1,7,30,60,9999],labels=['<=7','8-30','31-60','60+']); print('by puzzle gap x idle'); print(t[t.gap>=30].groupby(['gb','i3'],observed=True).apply(agg,include_groups=False).round(2).to_string())
        g=t[(t.gap>=60)&(t.idle<=14)].copy(); g['rate']=pd.cut(g.rgap,[-1,.5,1.5,3,9],labels=['<0.5','0.5-1.5','1.5-3','3+']); print('puzzle gap 60+, idle <=14, active days a week in between'); print(g.groupby('rate',observed=True).apply(agg,include_groups=False).round(2).to_string())
    for b,l,m in(('back60','blen60',60),('back','blen',30)):
        x=t[t[b].notna()].copy(); x['bb']=pd.cut(x[b],BB,labels=BL); print(f'days back after a break of {m}+ days from puzzling'); print(x.groupby('bb',observed=True).apply(agg,include_groups=False).round(2).to_string())
    if 'n' in t:
        print('close repetition (solves of the puzzle within 14 / 28 days before)')
