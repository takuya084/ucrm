<?php
namespace App\Console\Commands;

use App\Support\BillingPracticeData;
use Illuminate\Console\Command;

class CreateBillingPractice extends Command
{
    protected $signature = 'demo:billing-practice {--month=} {--reset : 今の練習データを終了扱いにして（削除はしない）、新しく作り直す}';
    protected $description = '標準のオフラインデモ専用：請求の練習用の事業所と、場面別の架空の児童を追加（本番では実行できません）';

    public function handle(BillingPracticeData $data): int
    {
        $month = (string) ($this->option('month') ?: now('Asia/Tokyo')->subMonthNoOverflow()->format('Y-m'));
        $password = bin2hex(random_bytes(18));
        $receipt = $this->option('reset') ? $data->reset($month, $password) : $data->create($month, $password);
        $this->line(json_encode($receipt + ['password' => $password], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return self::SUCCESS;
    }
}
