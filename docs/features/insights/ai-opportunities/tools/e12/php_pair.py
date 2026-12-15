import sys,os; sys.path.insert(0,'/Users/janmikes/www/speedpuzzling.cz/.claude/worktrees/v12-own-benchmark/docs/features/insights/ai-opportunities/tools/e12')
from c12 import *
k=['player','puzzle','solved','tracked']
def go(a,b):
    X=[]
    for cut in('2026-09-01','2026-06-01'):
        V=pd.read_pickle(L+f'V-R-{cut}.pkl')[k+['seconds','te','ki','gap']]
        A,B=[pd.read_csv(L+f'php-repeats-{cut}{t}.csv')[k+['v12']].drop_duplicates(k) for t in(a,b)]
        X.append(V[V.te].merge(A,on=k).merge(B,on=k,suffixes=('_a','_b')))
    d=pd.concat(X); d['ea']=np.abs(np.log(d.seconds/d.v12_a)); d['eb']=np.abs(np.log(d.seconds/d.v12_b)); pid=pd.factorize(d.player)[0];K=pid.max()+1;rng=np.random.default_rng(1);W=[np.bincount(rng.integers(0,K,K),minlength=K) for _ in range(1000)]
    for n,m in(('all',d.ki>=0),('away 8-30',(d.ki>7)&(d.ki<=30)),('away 31+',d.ki>30),('away 31-90',(d.ki>30)&(d.ki<=90)),('away 91+',d.ki>90)):
        m=m.values; P=np.bincount(pid[m],d.ea.values[m],K);Q_=np.bincount(pid[m],d.eb.values[m],K); bs=[100*((w@Q_)/(w@P)-1) for w in W]
        print(a or 'v12','->',b,n,m.sum(),'players',len(set(pid[m])),f'{100*(Q_.sum()/P.sum()-1):+.2f}% [{np.percentile(bs,2.5):+.2f},{np.percentile(bs,97.5):+.2f}]')
go('-no_v12_away',''); go('','-recorded')
