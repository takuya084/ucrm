<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\UsageRecord;
use Illuminate\Console\Command;

class AuditAttendancePrecision extends Command
{
    protected $signature = 'attendance:audit-precision {facility : 事業所ID}';
    protected $description = '同じ分のまま秒が消えた更新候補を監査ログから集計します（読み取り専用）';

    public function handle(): int
    {
        $facility = filter_var($this->argument('facility'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$facility) {
            $this->error('事業所IDを指定してください。');
            return self::INVALID;
        }

        $counts = ['check_in_time' => 0, 'check_out_time' => 0];
        $logs = AuditLog::where('facility_id', $facility)->where('auditable_type', UsageRecord::class)
            ->where('action', 'updated')->select(['id', 'old_values', 'new_values'])->lazyById(200);
        foreach ($logs as $log) {
            foreach (array_keys($counts) as $field) {
                $old = $log->old_values[$field] ?? '';
                $new = $log->new_values[$field] ?? '';
                if (is_string($old) && preg_match('/^([01]\d|2[0-3]):[0-5]\d:(0[1-9]|[1-5]\d)$/D', $old)
                    && in_array($new, [substr($old, 0, 5), substr($old, 0, 5).':00'], true)) {
                    ++$counts[$field];
                }
            }
        }
        $this->line("更新候補（来所 {$counts['check_in_time']}件、退所 {$counts['check_out_time']}件）");
        $this->line('意図した修正も含みます。監査ログに残っていない変更は検出できません。');

        return self::SUCCESS;
    }
}
