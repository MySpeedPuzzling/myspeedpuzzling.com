"""E10 lab (../../10-gap-experiments.md): the flexible model against v10, group by group. python flexible.py r-0901.pkl r-1001.pkl
Needs numpy, pandas, lightgbm. LAB = the folder with r-*.csv (evaluate-predictions --repeats-csv) and solves.csv (solves.sql)."""
import pandas as pd, numpy as np, lightgbm as lgb, warnings, sys; warnings.filterwarnings('ignore')
rng=np.random.default_rng(1)
B=['all','<30d','1-3m','3-12m','1-2y','2y+','60d+']
def load(f):
    d=pd.read_pickle(f); ls=np.log
    for m in('v8','v9','v10','statistical','view'): d['L'+m]=ls(d[m])
    d['y']=ls(d.seconds); d['e']=d.y-d.Lv10
    d['lgap']=ls(1+d.gap/30.); d['lview']=d.Lview-d.Lstatistical; d['lshift']=d.Lv10-d.Lstatistical; d['lw']=ls(d.v10_h80/d.v10_l80); d['lpc']=ls(d.pieces); d['lpp']=d.Lv10-d.lpc
    for c in('last','best','first','mean3'): d['d_'+c]=d[c]-d.Lv10
    for c in('span','prevgap','n60','n7','n','a7','a30','a90','abrk','idle','nr','nlong','pzn','tenure','day','solo','groups'): d['l_'+c]=ls(1+d[c].clip(lower=0))
    d['sh']=np.select([d.gap<30,d.gap<90,d.gap<365,d.gap<730],[0,1,2,3],4)
    return d
G={
 'v10 inputs':['lgap','l_n','lpc','lpp','lw','spread','l_solo','l_groups','bias','long_miss','lview','lshift'],
 'this puzzle':['d_last','d_best','d_first','d_mean3','sdown','l_span','l_prevgap','l_n60','l_n7','sameday','lastres'],
 'own misses':['r5','r100','rall','l_nr','l_nlong','rshort','rmid','rlong10','rsame','rsim'],
 'form now':['rd3','nd3','rd14','rd60','f20','fd14','fbrk','rbrk'],
 'activity':['l_a7','l_a30','l_a90','l_abrk','l_idle','l_day','l_tenure'],
 'puzzle (others)':['pzr','l_pzn'],
}
ALL=sum(G.values(),[])
def fit(d,F,tr,seed=1,y=None):
    out=0
    for s in range(3):
        m=lgb.LGBMRegressor(objective='l1',n_estimators=350,learning_rate=.03,num_leaves=15,min_child_samples=300,subsample=.8,subsample_freq=1,colsample_bytree=.7,verbose=-1,random_state=seed+s,n_jobs=6)
        t=(d.e if y is None else y).clip(-.5,.5); m.fit(d.loc[tr,F],t[tr]); out=out+m.predict(d[F])/3
    return out,m
def mk(d,te): return {'all':te,'<30d':te&(d.sh==0),'1-3m':te&(d.sh==1),'3-12m':te&(d.sh==2),'1-2y':te&(d.sh==3),'2y+':te&(d.sh==4),'60d+':te&(d.gap>=60)}
def line(name,d,p,te,base=None,ci=False):
    b=np.abs(d.e.values) if base is None else base; n=np.abs(d.e.values-p); s=f'{name:26s}'
    for k,m in mk(d,te).items():
        m=m.values; r=100*(n[m].mean()/b[m].mean()-1); s+=f' {k} {r:+5.2f}'
        if ci and k in('all','3-12m','1-2y','2y+','60d+'):
            pl=pd.factorize(d.player.values[m])[0]; nb=np.bincount(pl,b[m]); nn=np.bincount(pl,n[m]); q=[]
            for _ in range(400):
                w=np.bincount(rng.integers(0,len(nb),len(nb)),minlength=len(nb)); q.append(100*((w@nn)/(w@nb)-1))
            s+='[%.2f,%.2f]'%tuple(np.percentile(q,[2.5,97.5]))
    print(s,flush=True)
if __name__=='__main__':
  for f in sys.argv[1:]:
    d=load(f); te=d.after_cut==1; tr=~te
    print('\n#####',f,'train',tr.sum(),'test',te.sum(),{k:int(m.sum()) for k,m in mk(d,te).items()})
    print('v10 MAE',{k:round(d.e[m].abs().mean(),4) for k,m in mk(d,te).items()},'median bias %',{k:round(100*d.e[m].median(),1) for k,m in mk(d,te).items()})
    line('v9 vs v10',d,(d.Lv9-d.Lv10).values,te); line('v8 vs v10',d,(d.Lv8-d.Lv10).values,te)
    p,m=fit(d,ALL,tr); line('flexible, everything',d,p,te,ci=True); d['gbm']=p
    imp=sorted(zip(ALL,m.booster_.feature_importance('gain')),key=lambda x:-x[1]); t=sum(x[1] for x in imp); print('  gain %:',' '.join(f'{a}={100*b/t:.0f}' for a,b in imp[:16]))
    sh=d.e.sample(frac=1,random_state=3).set_axis(d.index); line('placebo (shuffled target)',d,fit(d,ALL,tr,y=sh)[0],te)
    b=G['v10 inputs']; line('v10 inputs only',d,fit(d,b,tr)[0],te,ci=True)
    for g in list(G)[1:]: line('v10 inputs + '+g,d,fit(d,b+G[g],tr)[0],te); line('everything − '+g,d,fit(d,[c for c in ALL if c not in G[g]],tr)[0],te)
    d.to_pickle(f.replace('.pkl','.g.pkl'))
