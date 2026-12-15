<?php
// v12 and v13 fitted before a cut on evaluate-predictions' repeats (v7 - v11 fitted before it too): php php_run.php <cut>, LAB = the folder with
// repeats-<cut>.csv, solves.csv (every boxed solo solve: player, puzzle, solved, tracked, seconds) and activity.csv (../e12/activity.sql)
require getcwd().'/vendor/autoload.php';
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\{OwnRecordFitter,UsualChangeFitter};
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChange;
use SpeedPuzzling\Web\Value\{CandidateFeatures,OwnRecordRow,PiecesGroup,PredictedSolve};
$cut=$argv[1]; $L=getenv('LAB'); $to=(float)strtotime($cut.' UTC'); $from=(float)strtotime($cut.' UTC -12 months');
$act=[]; $tmp=[]; $h=fopen("$L/activity.csv",'r'); fgetcsv($h,escape:'');
while($r=fgetcsv($h,escape:''))$tmp[$r[0]][]=[(float)$r[1],(float)$r[2]];
foreach($tmp as $p=>$l){usort($l,fn($a,$b)=>$a<=>$b);foreach($l as $x){$act[$p][]=$x[0];$act[$p][]=$x[1];}} unset($tmp);
$h=fopen("$L/repeats-$cut.csv",'r'); $head=fgetcsv($h,escape:''); $rows=[]; $meta=[];
while($r=fgetcsv($h,escape:'')){$r=array_combine($head,$r); if($r['v11_h80']<=$r['v11_l80'])continue;
  $rows[]=[new OwnRecordRow($r['player'],(float)$r['solved'],(float)$r['tracked'],(int)$r['seconds'],(int)$r['v11'],(int)$r['v11_l80'],(int)$r['v11_l50'],(int)$r['v11_h50'],(int)$r['v11_h80'],PiecesGroup::from($r['size']),(int)$r['gap']),$r['puzzle'],(int)$r['v7']];}
usort($rows,fn($a,$b)=>[$a[0]->player,$a[0]->solved,$a[0]->tracked]<=>[$b[0]->player,$b[0]->solved,$b[0]->tracked]);
$inputs=[...OwnRecordFitter::withInputs(array_column($rows,0),$act)];
$part=(new OwnRecordFitter())->fit($inputs,$from,$to,CandidateFeatures::kept(),true); $v12=[];
foreach($inputs as $i=>[$row,$in]){$b=new TimePredictionResult($row->predicted,$row->low50,$row->high50,0.0,true,range80LowSeconds:$row->low80,range80HighSeconds:$row->high80);
  $v12["$row->player|{$rows[$i][1]}|$row->solved|$row->tracked"]=[$part->apply($b,$in,$row->gapDays),$rows[$i][2],$row->predicted];}
unset($inputs,$act,$rows);
$solves=function()use($L,&$v12){$h=fopen("$L/solves.csv",'r');fgetcsv($h,escape:'');while($r=fgetcsv($h,escape:'')){[$s,$t]=[(float)$r[2],(float)$r[3]];$p=$v12["$r[0]|$r[1]|$s|$t"]??null;yield new PredictedSolve($r[0],$r[1],(int)$r[4],$s,$t,$p?$p[0]->predictedSeconds:null,$p?$p[1]:null);}};
$t0=microtime(true); $m=(new UsualChangeFitter())->fit($solves,$to);
printf("%s fit %.1f s, problem: %s, mem %d MB\n%s\n",$cut,microtime(true)-$t0,$m->problem()??'none',memory_get_peak_usage(true)/1e6,json_encode($m->toArray()));
$o=fopen("$L/v13-$cut.csv",'w'); fputcsv($o,['player','solved','kind','solves','last','seconds','v7','v11','v12','l80','l50','h50','h80','v13','m80','m50','n50','n80'],escape:'');
foreach(UsualChangeFitter::repeats($solves()) as [$s,$last,$known]){ if($s->solved<$to)continue; $b=$v12["$s->player|$s->puzzle|$s->solved|$s->tracked"]; $p=$m->apply($b[0],$s->v7,$last,$known);
  fputcsv($o,[$s->player,$s->solved,UsualChange::kind($last->gapDays,$last->solves),$last->solves,$last->seconds,$s->seconds,$s->v7,$b[2],$s->v12,$b[0]->range80LowSeconds,$b[0]->rangeLowSeconds,$b[0]->rangeHighSeconds,$b[0]->range80HighSeconds,$p->predictedSeconds,$p->range80LowSeconds,$p->rangeLowSeconds,$p->rangeHighSeconds,$p->range80HighSeconds],escape:''); }
