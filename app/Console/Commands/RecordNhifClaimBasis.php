<?php

namespace App\Console\Commands;

use App\Models\{AuditLog, BillingDetail, BillingExport, NhifClaimBasisRecord, Staff};
use App\Services\Billing\Nhif\NhifClaimBasis;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Storage};
use ZipArchive;

/** Only a verified, uniquely attributable original claim can establish historical values. */
final class RecordNhifClaimBasis extends Command
{
    protected $signature = 'billing:record-claim-basis {facility} {month} {--child=*} {--export=} {--sha256=} {--user=} {--apply}';
    protected $description = '確定済み明細の未確認一覧。復元は照合済みの単独児童の原請求ZIPのみ';

    public function handle(NhifClaimBasis $basis): int
    {
        $ids = $this->option('child');
        $apply = $this->option('apply');
        $positive = fn ($v) => preg_match('/^[1-9]\d*$/D', (string) $v);
        if (!$ids || count(array_filter($ids,$positive)) !== count($ids) || !$positive($this->argument('facility'))
            || !preg_match('/^\d{4}-(0[1-9]|1[012])$/D', $this->argument('month'))) {
            $this->error('事業所・対象月・対象児童（--child）を指定してください。');
            return self::INVALID;
        }
        if ($apply && (count($ids) !== 1 || !$positive($this->option('export')) || !$positive($this->option('user'))
            || !preg_match('/^[a-f0-9]{64}$/D', (string)$this->option('sha256')))) {
            $this->error('1人ずつ、照合した原請求の --export、--sha256 と管理者の --user が必要です。');
            return self::INVALID;
        }

        return DB::transaction(function () use ($basis, $ids, $apply) {
            $facility = (int)$this->argument('facility');
            $details = BillingDetail::whereIn('child_id', $ids)->whereIn('status', NhifClaimBasis::LOCKED_STATUSES)
                ->whereHas('billingPeriod', fn ($q) => $q->where('facility_id', $facility)->where('year_month', $this->argument('month')))
                ->when($apply, fn ($q) => $q->lockForUpdate())->get();
            if ($details->count() !== count($ids) || $details->pluck('child_id')->unique()->count() !== count($ids)) {
                $this->error('対象明細を一意に特定できません。');
                return self::FAILURE;
            }
            foreach ($details as $detail) {
                if ($basis->latest($detail)) {
                    $this->line("児童ID {$detail->child_id} 記録済み・変更なし");
                    continue;
                }
                $exports = BillingExport::where('facility_id', $facility)->where('billing_period_id', $detail->billing_period_id)
                    ->where('kind', 'bundle')->where('is_submitted', true)->whereNotNull('submitted_at')
                    ->when($apply, fn ($q) => $q->lockForUpdate())->get()
                    ->filter(fn ($e) => in_array($detail->child_id, $e->child_ids ?? [], true) || !$e->child_ids);
                $export = $exports->count() === 1 ? $exports->first() : null;
                $payload = $export && $export->child_ids === [$detail->child_id] && $export->hasMatchingContents()
                    ? $this->original($detail, $export) : null;
                $this->line("児童ID {$detail->child_id} 明細ID {$detail->id} ".($payload ? "復元候補 原請求ID {$export->id}" : '未確認・復元不可'));
                if (!$apply) continue;
                if (!$payload || $export->id !== (int)$this->option('export') || !hash_equals($export->content_sha256, $this->option('sha256'))
                    || !Staff::where('facility_id', $facility)->where('user_id', $this->option('user'))->where('is_active', true)->where('role','admin')->exists()) {
                    return self::FAILURE;
                }
                $payload['recovery'] = ['source'=>'submitted_k11','export_id'=>$export->id,'sha256'=>$export->content_sha256,
                    'recovered_at'=>now()->toIso8601String(),'reviewer_id'=>(int)$this->option('user')];
                NhifClaimBasisRecord::create(['facility_id'=>$facility,'billing_detail_id'=>$detail->id,'revision'=>1,
                    'payload'=>$payload,'payload_sha256'=>hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE)),'created_by'=>$this->option('user')]);
                AuditLog::record('billing.nhif_basis_recovered', $detail, null, $payload['recovery']);
            }
            return self::SUCCESS;
        });
    }

    private function original(BillingDetail $detail, BillingExport $export): ?array
    {
        $zip = new ZipArchive();
        $bytes = Storage::disk('local')->get($export->file_path);
        if (!$bytes || !hash_equals($export->content_sha256, hash('sha256', $bytes))) return null;
        $tmp = tmpfile();
        if (!$tmp || fwrite($tmp,$bytes) !== strlen($bytes)) return null;
        try {
            if ($zip->open(stream_get_meta_data($tmp)['uri']) !== true) return null;
            $opened = true;
            $ym = str_replace('-', '', $this->argument('month'));
            $matches = [];
            for ($i=0; $i<$zip->numFiles; $i++) {
                if (str_starts_with($zip->getNameIndex($i), 'K11')) $matches[] = $i;
            }
            if (count($matches)!==1 || $zip->getNameIndex($matches[0]) !== 'K11'.substr($ym,2).'.CSV') return null;
            $data = $zip->getFromIndex($matches[0]);
            if (!$data) return null;
            $rows = [];
            foreach (explode("\r\n",mb_convert_encoding($data,'UTF-8','SJIS-win')) as $line) {
                $row = array_slice(str_getcsv($line, ',', '"', ''),2);
                if (($row[0]??'') !== 'K122') continue;
                if (($row[2]??'') !== $ym || count($row)<6) return null;
                $rows[$row[1]][] = $row;
            }
            foreach (['01'=>35,'02'=>12,'04'=>33,'05'=>11] as $key=>$length) {
                if (count($rows[$key]??[])!==1 || count($rows[$key][0])!==$length) return null;
            }
            $base=$rows['01'][0]; $day=$rows['02'][0]; $contract=$rows['05'][0];
            foreach ($rows as $group) foreach ($group as $r) {
                if (array_slice($r,2,4)!==array_slice($base,2,4)) return null;
            }
            if (!preg_match('/^\d{6}$/D',$base[3]) || !preg_match('/^\d{10}$/D',$base[5])
                || $base[4]!==$detail->billingPeriod->facility->facility_code || !$detail->recipientCertificate
                || $detail->recipientCertificate->certificate_number!==$base[5]
                || $detail->recipientCertificate->municipality_code!==$base[3]
                || $day[6]!==($detail->service_type==='jidou'?'61':'63')
                || ($rows['04'][0][6]??null)!==$day[6]
                || (string)$detail->total_units!==$base[19] || (string)$detail->total_amount!==$base[20]
                || (string)$detail->insurance_amount!==$base[27] || (string)$detail->total_days!==$day[9]) return null;
            $known = config('nhif.decision_service_codes')[$contract[6]]??null;
            if (!$known || $known[0]!==$detail->service_type || $known[2]>$this->argument('month')
                || !preg_match('/^\d{1,3}00$/D',$contract[7]) || (int)$contract[7]<100
                || !preg_match('/^\d{1,2}$/D',$contract[10]) || !(int)$contract[10]) return null;
            $dates=[];
            foreach ([$day[7],$day[8],$contract[8],$contract[9]] as $i=>$date) {
                if ($date==='' && $i%2) { $dates[]=null; continue; }
                $value=\DateTimeImmutable::createFromFormat('!Ymd',$date);
                if (!$value || $value->format('Ymd')!==$date) return null;
                $dates[]=$value->format('Y-m-d');
            }
            foreach ([0,2] as $i) {
                if (substr($dates[$i],0,7)>$this->argument('month') || ($dates[$i+1] &&
                    ($dates[$i+1]<$dates[$i] || substr($dates[$i+1],0,7)<$this->argument('month')))) return null;
            }
            return ['decision_service_code'=>$contract[6],'start_date'=>$dates[0],'end_date'=>$dates[1],
                'contract'=>['start'=>$dates[2],'end'=>$dates[3],'contracted_amount'=>intdiv((int)$contract[7],100),'record_number'=>(int)$contract[10]],
                'certificate'=>['certificate_number'=>$base[5],'municipality_code'=>$base[3]]];
        } finally {
            if (isset($opened)) $zip->close();
            fclose($tmp);
        }
    }
}
