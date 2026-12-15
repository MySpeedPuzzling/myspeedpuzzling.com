"""E12 lab: shared loading. LAB = folder with repeats-<cut>.csv, first-tries-<cut>.csv (evaluate-predictions) and solves.csv (e10/solves.sql)."""
import os, numpy as np, pandas as pd
L=os.environ['LAB']+'/'
CUTS={'2026-09-01':None,'2026-06-01':'2026-09-01','2026-03-01':'2026-06-01'}
ts=lambda d: pd.Timestamp(d,tz='UTC').timestamp()
GAPS=['<30d','1-3m','3-6m','6-12m','1-2y','2y+']
def gapb(g): return np.select([g<30,g<90,g<180,g<365,g<730],GAPS[:5],GAPS[5])
def solves():
    a=pd.read_csv(L+'solves.csv',usecols=['player_id','puzzle_id','solved','tracked','seconds','type','unboxed','first_attempt'])
    for c in('unboxed','first_attempt'): a[c]=a[c].astype(str).isin(['t','True'])
    a=a[(a.type=='solo')&~a.unboxed].sort_values(['player_id','puzzle_id','solved','tracked']).reset_index(drop=True)
    a['l']=np.log(a.seconds); g=a.groupby(['player_id','puzzle_id'],sort=False).l
    a['n']=g.cumcount(); a['last']=g.shift(1); a['first']=g.transform('first'); a['best']=g.cummin().groupby([a.player_id,a.puzzle_id],sort=False).shift(1)
    a['s2']=g.shift(2); a['s3']=g.shift(3); a['mean3']=a[['last','s2','s3']].mean(axis=1)
    a['fa1']=a.groupby(['player_id','puzzle_id'],sort=False).first_attempt.transform('first')
    return a
def repeats(cut,a):
    d=pd.read_csv(L+f'repeats-{cut}.csv')
    d=d.merge(a[['player_id','puzzle_id','solved','tracked','n','last','first','best','mean3','fa1']].rename(columns=dict(player_id='player',puzzle_id='puzzle')).drop_duplicates(['player','puzzle','solved','tracked']),on=['player','puzzle','solved','tracked'],how='left')
    return fin(d,'v11',cut)
def firsts(cut): return fin(pd.read_csv(L+f'first-tries-{cut}.csv'),'v7',cut)
def fin(d,m,cut):
    d['y']=np.log(d.seconds); d['p']=np.log(d[m]); d['e']=d.y-d.p; d['w']=np.log(d[m+'_h80']/d[m+'_l80'])/2.563
    for q in('l80','l50','h50','h80'): d['q_'+q]=np.log(d[f'{m}_{q}'])-d.p
    end=CUTS[cut]; d['te']=(d.after_cut==1)&((d.solved<ts(end)) if end else True); d['tr']=d.after_cut==0
    return d.sort_values(['player','solved','tracked']).reset_index(drop=True)
mad=lambda x: np.abs(x).mean()
