"""E12 C, look: centre and width by idle, gap, days back, practice. python c12c.py <cut>"""
import sys; from act import *
cut=sys.argv[1]; s=solves(); a=activity(); R=add(repeats(cut,s),a); F=add(firsts(cut),a); R.to_pickle(L+f'R-{cut}.pkl'); F.to_pickle(L+f'F-{cut}.pkl')
