"""E12 A: repeats predicted slower than an earlier time. python a12.py <cut> ..."""
import sys; from c12 import *
a=solves()
for cut in sys.argv[1:]:
    d=repeats(cut,a); t=d[d.te&d.n.ge(1)].copy(); print('\n########',cut,'test repeats',len(t),'n==previous %.4f'%(t.n==t.previous_solves).mean()); t['g']=gapb(t.gap)
    for m in('v10','v11'): t['r_'+m]=np.log(t[m])-t['first']
    t['ra']=t.y-t['first']; s=t[(t.n==1)&t.fa1&(t.pieces>=300)]
    print('-- 2nd tries after a marked first try, 300+ pieces:',len(s))
    print(s.groupby('g').apply(lambda x: pd.Series(dict(n=len(x),slower=100*(x.ra>0).mean(),pred10=100*(x.r_v10>0).mean(),pred11=100*(x.r_v11>0).mean(),med=100*x.ra.median(),med10=100*x.r_v10.median(),med11=100*x.r_v11.median())),include_groups=False).reindex(GAPS).round(1))
    for m in('v10','v11'):
        b=pd.cut(100*s['r_'+m],[-999,-5,0,3,7,999],labels=['<-5','-5..0','0..3','3..7','>7'])
        print('-- by how much slower',m,'says, all 2nd tries of 300+'); print(s.groupby(b,observed=False).apply(lambda x: pd.Series(dict(n=len(x),slower=100*(x.ra>0).mean(),actual=100*x.ra.median(),said=100*x['r_'+m].median(),signed=100*(x.y-np.log(x[m])).median(),miss=100*mad(x.y-np.log(x[m])),gap=x.gap.median())),include_groups=False).round(1))
