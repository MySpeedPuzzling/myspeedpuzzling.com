<?php
require getcwd().'/vendor/autoload.php';
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\OwnRecordFitter;
use SpeedPuzzling\Web\Value\{CandidateFeatures,OwnRecordRow,PiecesGroup,OwnRecordPart};
use SpeedPuzzling\Web\Results\TimePredictionResult;
[$_,$cut,$off]=[...$argv,''];
$off=$off!==''&&$off!=='-'?explode(',',$off):[]; $tag=$argv[3]??'';
$act=[]; $h=fopen(getenv('LAB').'/activity.csv','r'); fgetcsv($h,escape:''); $tmp=[];
while($r=fgetcsv($h,escape:'')) $tmp[$r[0]][]=[(float)$r[1],(float)$r[2]];
foreach($tmp as $p=>$l){ usort($l,fn($a,$b)=>$a<=>$b); $f=[]; foreach($l as $x){$f[]=$x[0];$f[]=$x[1];} $act[$p]=$f; } unset($tmp);
$to=(float)strtotime($cut.' UTC'); $from=(float)strtotime($cut.' UTC -12 months');
foreach(['first-tries'=>'v7','repeats'=>'v11'] as $kind=>$m){
  $h=fopen(getenv('LAB')."/$kind-$cut.csv",'r'); $head=fgetcsv($h,escape:''); $rows=[];
  while($r=fgetcsv($h,escape:'')){ $r=array_combine($head,$r); if($r[$m.'_h80']<=$r[$m.'_l80'])continue;
    $rows[]=[new OwnRecordRow($r['player'],(float)$r['solved'],(float)$r['tracked'],(int)$r['seconds'],(int)$r[$m],(int)$r[$m.'_l80'],(int)$r[$m.'_l50'],(int)$r[$m.'_h50'],(int)$r[$m.'_h80'],PiecesGroup::from($r['size']),$kind==='repeats'?(int)$r['gap']:null,$kind==='repeats'?null:(int)$r['k'],$kind==='repeats'?null:(float)$r['difficulty']),$r['puzzle']]; }
  usort($rows,fn($a,$b)=>[$a[0]->player,$a[0]->solved,$a[0]->tracked]<=>[$b[0]->player,$b[0]->solved,$b[0]->tracked]);
  $t=microtime(true); $pz=array_column($rows,1);
  $s=[]; foreach(OwnRecordFitter::withInputs(array_column($rows,0),$act) as $x)$s[]=$x; $t1=microtime(true);
  $part=(new OwnRecordFitter())->fit($s,$from,$to,CandidateFeatures::without($off),$kind==='repeats'); $t2=microtime(true);
  printf("%s %s inputs %.1fs fit %.1fs %s mem %d\n",$cut,$kind,$t1-$t,$t2-$t1,json_encode($part->toArray()),memory_get_peak_usage(true)/1e6);
  $o=fopen(getenv('LAB')."/php-$kind-$cut$tag.csv",'w'); fputcsv($o,['player','puzzle','solved','tracked','own','record','size_record','away','returning','v12','v12_l80','v12_l50','v12_h50','v12_h80'],escape:'');
  foreach($s as $i=>[$r,$n]){ $b=new TimePredictionResult($r->predicted,$r->low50,$r->high50,$r->difficulty??0.0,$kind==='repeats',range80LowSeconds:$r->low80,range80HighSeconds:$r->high80,kIndices:$r->solvers); $v=$part->apply($b,$n,$r->gapDays);
    fputcsv($o,[$r->player,$pz[$i],$r->solved,$r->tracked,$n->own,$n->record,$n->sizeRecord,$n->away,$n->returning,$v->predictedSeconds,$v->range80LowSeconds,$v->rangeLowSeconds,$v->rangeHighSeconds,$v->range80HighSeconds],escape:''); }
}
