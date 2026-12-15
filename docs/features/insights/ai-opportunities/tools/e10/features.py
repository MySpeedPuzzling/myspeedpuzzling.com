"""E10 lab (../../10-gap-experiments.md): every input strictly before the solve. python features.py r-0901.csv r-1001.csv
Needs numpy, pandas, lightgbm. LAB = the folder with r-*.csv (evaluate-predictions --repeats-csv) and solves.csv (solves.sql)."""
import os, sys
import pandas as pd, numpy as np
V=os.environ['LAB']+'/'
D=86400.
a=pd.read_csv(V+'solves.csv')
tf=lambda c: c.map({'t':True,'f':False}) if c.dtype!=bool else c
for c in('unboxed','first_attempt','has_comment','event'): a[c]=tf(a[c])
q=a[(a.type=='solo')&(~a.unboxed)].copy()
q=q.sort_values(['player_id','solved','tracked']).reset_index(drop=True)
q['l']=np.log(q.seconds)
q['res']=np.where(q.stat>0,(q.l-np.log(q.stat.where(q.stat>0))).clip(-1,1),np.nan)
q['rep']=(q.method=='personal')&q.res.notna(); q['ft']=(q.method!='personal')&q.res.notna()
q['prev']=q.groupby(['player_id','puzzle_id']).solved.shift()
q['g']=(q.solved-q.prev)/D
K=5.
sm=lambda x,k=K: x.sum()/(len(x)+k)
P={p:x for p,x in q.groupby('player_id')}
# every player's repeat residual per puzzle, in time order (for the puzzle's own repeat offset)
Z={p:(x.solved.values,x.tracked.values,x.res.values,x.player_id.values) for p,x in q[q.rep].sort_values(['solved','tracked']).groupby('puzzle_id')}
def build(f):
    r=pd.read_csv(V+f); out=[]; bad=0
    for pl,rr in r.groupby('player'):
        x=P.get(pl)
        so,tr,l,res,rep,ft,pz,g,pc=[x[c].values for c in('solved','tracked','l','res','rep','ft','puzzle_id','g','pieces')]
        for i,pu,s,t,pcs in zip(rr.index,rr.puzzle,rr.solved,rr.tracked,rr.pieces):
            b=(so<s)|((so==s)&(tr<t))           # strictly before
            m=np.flatnonzero(b&(pz==pu)); o={}
            if len(m)==0: bad+=1; continue
            L=l[m]; S=so[m]
            o.update(i=i,last=L[-1],best=L.min(),first=L[0],n=len(L),mean3=L[-3:].mean(),sdown=L.std() if len(L)>1 else np.nan,
              span=(S[-1]-S[0])/D,prevgap=(S[-1]-S[-2])/D if len(S)>1 else np.nan,n60=(S>=S[-1]-60*D).sum(),n7=(S>=S[-1]-7*D).sum(),
              sameday=(S>=s-D/2).sum(), lastres=res[m[-1]])
            R=np.flatnonzero(b&rep); e=res[R]; dt=(s-so[R])/D; gg=g[R]
            o.update(r5=sm(e[-5:],2),r20=sm(e[-20:]),r100=sm(e[-100:],10),rall=sm(e,10),nr=len(R),
              rlong=sm(e[gg>=60]),nlong=(gg>=60).sum(),rshort=sm(e[gg<30]),rmid=sm(e[(gg>=30)&(gg<60)]),
              rlong10=sm(e[gg>=60][-10:]),rsame=sm(e[pc[R]==pcs]),
              rd3=sm(e[dt<=3],2),nd3=(dt<=3).sum(),rd14=sm(e[dt<=14],3),rd60=sm(e[dt<=60],5),
              rsim=(lambda w:(w*e).sum()/(w.sum()+3))(np.exp(-np.abs(np.log((gg+10)/((s-S[-1])/D+10)))/0.5)) if len(R) else 0.)
            F=np.flatnonzero(b&ft); f_=res[F]; df=(s-so[F])/D
            brk=so[F]>S[-1]
            o.update(f20=sm(f_[-20:]),fd14=sm(f_[df<=14],3),fbrk=sm(f_[brk][-30:]),
              rbrk=sm(e[so[R]>S[-1]][-30:]))
            A=so[b]
            o.update(a7=(A>=s-7*D).sum(),a30=(A>=s-30*D).sum(),a90=(A>=s-90*D).sum(),abrk=(A>S[-1]).sum(),idle=(s-A[-1])/D,
              day=(A==s).sum(),tenure=(s-A[0])/D)
            z=Z.get(pu)
            if z is None: o.update(pzr=0.,pzn=0)
            else:
                k=((z[0]<s)|((z[0]==s)&(z[1]<t)))&(z[3]!=pl); o.update(pzr=sm(z[2][k],10),pzn=k.sum())
            out.append(o)
    F=pd.DataFrame(out).set_index('i'); r=r.join(F,how='left'); print(f,len(r),'no earlier solve found',bad,'n==previous_solves %.4f'%(r.n==r.previous_solves).mean(),'r20~bias max diff',np.nanmax(np.abs(r.r20-r.bias)),'rlong~long',np.nanmax(np.abs(r.rlong-r.long_miss)))
    r.to_pickle(f.replace('.csv','.pkl'))
for f in sys.argv[1:]: build(f)
