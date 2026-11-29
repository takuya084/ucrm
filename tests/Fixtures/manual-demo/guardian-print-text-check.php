<?php
foreach(['performance','child','document'] as $mode){
 $text=file_get_contents('/tmp/guardian-'.$mode.'.txt');
 if(!str_contains($text,'サービス提供実績記録票')||!preg_match('/\d{2}:\d{2}/u',$text))throw new RuntimeException('Printed actuals missing.');
 $performance=strpos($text,'サービス提供実績記録票');
 if($mode==='performance'){
  if(str_contains($text,'利用料請求書')||str_contains($text,'法定代理受領額通知書'))throw new RuntimeException('Unselected document included.');
 }else{
  $invoice=strpos($text,'利用料請求書');$proxy=strpos($text,'法定代理受領額通知書');
  if($invoice===false||$proxy===false||$invoice<=$performance||$proxy<=$invoice)throw new RuntimeException('Packet order incorrect.');
  if($mode==='child'){
   $next=strpos($text,'サービス提供実績記録票',$performance+1);
   if($next===false||$next<=$proxy)throw new RuntimeException('Child packet split.');
  }else{
   $last=strrpos($text,'サービス提供実績記録票');
   if($last>=$invoice)throw new RuntimeException('Document grouping incorrect.');
  }
 }
}
echo "GUARDIAN_PRINT_JAPANESE_TEXT_AND_ORDER_OK\n";
