<?php
use Illuminate\Support\Facades\{Artisan,DB};
try {
 if(PHP_SAPI!=='cli'||getenv('DEMO_APP')!=='u'||getenv('MANUAL_DEMO')!=='1'||PHP_VERSION!=='8.3.37'||@file_get_contents('/opt/manual-demo-marker')!=='local-manual-demo-v1'||is_file('/app/.env')||!is_file('/data/ready'))throw new RuntimeException('Guarded PHP 8.3.37 demo required.');
 $app=require '/demo/bootstrap.php';$phase=$argv[1]??'';
 $main='/data/database.sqlite';$stage='/data/billing-tutorial-v1.staging.sqlite';$before='/data/billing-tutorial-v1.before.sqlite';$record='/data/billing-tutorial-v1.json';
 $migrations=['2026_12_06_000001_add_billing_practice_checks_to_users'];
 $newMigrations=[];$excluded=null;
 if($phase==='prepare'){
  if(!is_file($main)||is_link($main))throw new RuntimeException('Original database is missing or linked.');
  $pdoBefore=new PDO('sqlite:'.$main);$applied=$pdoBefore->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);$pdoBefore=null;
  $newMigrations=array_values(array_diff($migrations,$applied));
  $excluded=$newMigrations?implode(',',array_map(fn($v)=>"'".$v."'",$newMigrations)):null;
 }
 $quote=static fn($v)=>'"'.str_replace('"','""',$v).'"';
 $checkpoint=static function(){
  $r=DB::connection()->getPdo()->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(PDO::FETCH_NUM);
  if((int)$r[0]!==0)throw new RuntimeException('Database has an active writer.');DB::purge();
 };
 $fingerprint=static function(PDO $pdo,?array $spec=null)use($quote,$excluded):array{
  if($spec===null){$spec=[];foreach($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table)$spec[$table]=['columns'=>array_column($pdo->query('PRAGMA table_info('.$quote($table).')')->fetchAll(PDO::FETCH_ASSOC),'name')];}
  $result=[];foreach($spec as $table=>$info){
   $sql='SELECT '.implode(',',array_map($quote,$info['columns'])).' FROM '.$quote($table);
   if($table==='migrations'&&$excluded)$sql.=' WHERE migration NOT IN ('.$excluded.')';
   $sql.=' ORDER BY rowid';$hash=hash_init('sha256');$count=0;
   $statement=$pdo->query($sql);while(($row=$statement->fetch(PDO::FETCH_NUM))!==false){hash_update($hash,json_encode(array_map(fn($v)=>$v===null?null:(string)$v,$row),JSON_THROW_ON_ERROR)."\n");$count++;}
   $result[$table]=['columns'=>$info['columns'],'rows'=>$count,'sha256'=>hash_final($hash)];
  }return $result;
 };
 if($phase==='prepare'){
  foreach([$stage,$before,$record] as $path)if(file_exists($path)||is_link($path))throw new RuntimeException('Previous billing update record exists; do not retry.');
  // Read the original encrypted bytes directly. New fields intentionally do not exist yet.
  $checkpoint();$original=hash_file('sha256',$main);$pdo=new PDO('sqlite:'.$main);$spec=$fingerprint($pdo);$pdo=null;
  if(!copy($main,$stage))throw new RuntimeException('Cannot create temporary database.');chmod($stage,0600);
  config(['database.connections.sqlite.database'=>$stage]);DB::purge();
  foreach($newMigrations as $migration)if(Artisan::call('migrate',['--force'=>true,'--path'=>'database/migrations/'.$migration.'.php'])!==0)throw new RuntimeException('Schema update failed.');
  if($fingerprint(DB::connection()->getPdo(),$spec)!==$spec)throw new RuntimeException('Original records changed during schema update.');
  // Existing encrypted rows are immutable. The new board appends cases, evidence upgrades and audit entries.
  foreach($spec as $table=>$info){
   $sql='SELECT '.implode(',',array_map($quote,$info['columns'])).' FROM '.$quote($table);
   if($table==='migrations'&&$excluded)$sql.=' WHERE migration NOT IN ('.$excluded.')';
   $sql.=' ORDER BY rowid LIMIT '.(int)$info['rows'];$hash=hash_init('sha256');$count=0;
   $statement=DB::connection()->getPdo()->query($sql);
   while(($row=$statement->fetch(PDO::FETCH_NUM))!==false){hash_update($hash,json_encode(array_map(fn($v)=>$v===null?null:(string)$v,$row),JSON_THROW_ON_ERROR)."\n");$count++;}
   if($count!==$info['rows']||hash_final($hash)!==$info['sha256'])throw new RuntimeException('Original encrypted records changed: '.$table);
  }

  if(Artisan::call('privacy:verify')!==0||DB::connection()->getPdo()->query('PRAGMA foreign_key_check')->fetchAll())throw new RuntimeException('Encryption/foreign keys failed.');
  $boards=0;
  foreach(\App\Models\BillingPeriod::orderBy('id')->get(['id','facility_id','year_month']) as $period){
   $view=app(\App\Services\Billing\BillingBoard::class)->state((int)$period->facility_id,$period->year_month);
   if(count($view['flow']??[])!==9)throw new RuntimeException('Billing flow projection missing.');$boards++;unset($view);
  }
  if($fingerprint(DB::connection()->getPdo(),$spec)!==$spec)throw new RuntimeException('Read-only board verification changed existing records.');
  $checkpoint();$report=['before_sha256'=>$original,'staged_sha256'=>hash_file('sha256',$stage),'records_preserved'=>true,'encrypted'=>true,'foreign_keys'=>true,'migrations'=>$newMigrations];
  file_put_contents($record,json_encode($report,JSON_THROW_ON_ERROR));chmod($record,0600);
 }elseif($phase==='commit'){
  DB::purge();$report=json_decode(file_get_contents($record),true,512,JSON_THROW_ON_ERROR);
  if(file_exists($before)||hash_file('sha256',$main)!==$report['before_sha256']||hash_file('sha256',$stage)!==$report['staged_sha256'])throw new RuntimeException('Database fingerprints differ.');
  foreach([$main.'-wal',$stage.'-wal'] as $path)if(is_file($path)&&filesize($path)!==0)throw new RuntimeException('Uncheckpointed database writes.');
  foreach([$main.'-wal',$main.'-shm',$stage.'-wal',$stage.'-shm'] as $path)if(is_file($path))unlink($path);
  if(!copy($main,$before))throw new RuntimeException('Cannot retain original database.');chmod($before,0600);
  if(!rename($stage,$main))throw new RuntimeException('Cannot activate staged database.');
  $report=['committed'=>true,'records_preserved'=>true];
 }elseif($phase==='undo'){
  DB::purge();$report=['returned'=>false];
  if(is_file($before)){
   $saved=json_decode(file_get_contents($record),true,512,JSON_THROW_ON_ERROR);
   if(hash_file('sha256',$before)!==$saved['before_sha256'])throw new RuntimeException('Original database fingerprint differs.');
   foreach([$main.'-wal',$main.'-shm'] as $path)if(is_file($path))unlink($path);
   if(!rename($before,$main))throw new RuntimeException('Cannot restore database.');$report=['returned'=>true];
  }
 }elseif($phase==='check'){
  if(Artisan::call('privacy:verify')!==0||DB::connection()->getPdo()->query('PRAGMA foreign_key_check')->fetchAll())throw new RuntimeException('Encryption/foreign keys failed.');
  if(!\Illuminate\Support\Facades\Schema::hasTable('billing_workflow_events'))throw new RuntimeException('Workflow schema missing.');
  if(!\Illuminate\Support\Facades\Schema::hasTable('billing_child_cases')||!\Illuminate\Support\Facades\Schema::hasColumn('recipient_certificates','cap_managing_external_facility_id'))throw new RuntimeException('Billing board schema missing.');
  if(!\Illuminate\Support\Facades\Schema::hasTable('guardian_invoice_correction_events')||!\Illuminate\Support\Facades\Schema::hasColumn('users','billing_guide_detail')||!\Illuminate\Support\Facades\Schema::hasColumn('billing_child_cases','calculation_checks'))throw new RuntimeException('Phase 3/4 schema missing.');
  if(!\Illuminate\Support\Facades\Schema::hasColumn('users','billing_practice_checks'))throw new RuntimeException('Tutorial checklist schema missing.');
  $report=['php'=>PHP_VERSION,'encrypted'=>true,'foreign_keys'=>true,'workflow_events'=>DB::table('billing_workflow_events')->count(),'child_cases'=>DB::table('billing_child_cases')->count()];
 }else throw new RuntimeException('Unknown maintenance operation.');
 echo json_encode($report,JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $error){fwrite(STDERR,'FAIL: '.get_class($error).': '.$error->getMessage()."\n");exit(1);}
