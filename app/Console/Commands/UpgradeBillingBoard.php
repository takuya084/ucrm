<?php
namespace App\Console\Commands;
use App\Models\BillingPeriod;
use App\Services\Billing\BillingBoard;
use Illuminate\Console\Command;
final class UpgradeBillingBoard extends Command {
 protected $signature='billing:upgrade-board {--facility=}';
 protected $description='既存の請求確定・照合・入金の根拠を児童単位に引き継ぐ（請求計算・配布記録は作成しない）';
 public function handle(BillingBoard $board):int {
  $count=0;
  BillingPeriod::query()->when($this->option('facility'),fn($q)=>$q->where('facility_id',(int)$this->option('facility')))->orderBy('id')->chunkById(50,function($periods)use($board,&$count){foreach($periods as $period){$board->upgradeLegacyEvidence($period->facility_id,$period->year_month);$count++;}});
  $this->info('既存の請求根拠を引き継ぎました：'.$count.'か月');return self::SUCCESS;
 }
}
