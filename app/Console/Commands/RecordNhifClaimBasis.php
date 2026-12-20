<?php

namespace App\Console\Commands;

use App\Models\BillingDetail;
use App\Services\Billing\Nhif\NhifClaimBasis;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * 本変更より前に確定した請求には、確定時点の明細書根拠（契約・受給者証・開始日）が記録されていない。
 * 管理者が当時の受給者証・事業者記入欄と照合したうえで、児童・月を指定して記録する。自動実行・一括推定はしない。
 */
final class RecordNhifClaimBasis extends Command
{
    protected $signature = 'billing:record-claim-basis {facility : 事業所ID} {month : 対象月 YYYY-MM} {--child=* : 児童ID（複数可）} {--user= : 記録者のユーザーID} {--apply : 表示した内容を記録する}';

    protected $description = '確定済みで確定時点の根拠がない請求に、照合済みの契約・受給者証の根拠を記録する（--apply なしは表示のみ）';

    public function handle(NhifClaimBasis $basis): int
    {
        $children = array_map('intval', (array) $this->option('child'));
        if (!$children) {
            $this->error('児童IDを --child で指定してください（全児童の一括記録はしません）。');
            return self::INVALID;
        }
        $details = BillingDetail::whereIn('child_id', $children)->whereIn('status', NhifClaimBasis::LOCKED_STATUSES)
            ->whereHas('billingPeriod', fn ($q) => $q->where('facility_id', (int) $this->argument('facility'))->where('year_month', $this->argument('month')))
            ->with(['billingPeriod', 'child:id,name'])->get();

        foreach ($details as $detail) {
            if ($basis->latest($detail)) {
                $this->line("{$detail->child_id}: 確定時点の根拠は記録済みです（変更しません）。");
                continue;
            }
            $current = $basis->resolve($detail);
            $this->table(['項目', '現在の登録内容から決まる値'], [
                ['決定サービスコード', $current['decision_service_code']],
                ['受給者証番号', $current['certificate']['certificate_number']],
                ['市町村番号', $current['certificate']['municipality_code']],
                ['開始年月日', $current['start_date']],
                ['終了年月日', $current['end_date']],
                ['契約支給量', $current['contract']['contracted_amount'] ?? null],
                ['契約日', $current['contract']['start'] ?? null],
                ['契約終了日', $current['contract']['end'] ?? null],
                ['事業者記入欄番号', $current['contract']['record_number'] ?? null],
            ]);
            if ($current['issues']) {
                $this->error("{$detail->child_id}: 必須情報が不足しているため記録できません（".implode(', ', array_column($current['issues'], 'code')).'）。');
                continue;
            }
            if (!$this->option('apply')) {
                $this->warn("{$detail->child_id}: 表示のみ。当時の受給者証と照合して一致していれば --apply を付けて再実行してください。");
                continue;
            }
            try {
                $record = $basis->freeze($detail, $this->option('user') ? (int) $this->option('user') : null);
                $this->info("{$detail->child_id}: 確定時点の根拠を記録しました（revision {$record->revision}）。");
            } catch (ValidationException $e) {
                $this->error("{$detail->child_id}: ".collect($e->errors())->flatten()->first());
            }
        }

        return self::SUCCESS;
    }
}
