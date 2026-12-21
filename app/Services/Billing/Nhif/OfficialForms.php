<?php

namespace App\Services\Billing\Nhif;

use App\Exceptions\BillingIssueException;
use App\Models\BillingExport;
use App\Models\BillingPeriod;
use App\Models\ServiceCodeMaster;
use App\Services\Billing\BillingClaimScope;
use App\Services\Billing\IssueCatalog;
use App\Services\Billing\NhifCsvExportService;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * 国の様式による帳票（請求書 様式第一・明細書 様式第二・実績記録票 様式3／様式5・上限額管理結果票 様式第18号）の表示用データ。
 *
 * 金額・日数・コード・加算の記載は、提出用の電子請求データ（CSV）を読み直した値だけを使う。
 * 確定済みは作成済みの提出用ファイル、未確定は同じ生成処理で一時的に作ったファイル（読み終えたら削除）から作る。
 * 氏名・事業所名など電子請求データにない記載だけを、受給者証番号で対応づけた元データから補う。
 */
final class OfficialForms
{
    /** 様式5（放課後等デイサービス）・様式3（児童発達支援）の加算欄: 見出し => [明細情報の項番, 様式の対象] */
    public const RECORD_COLUMNS = [
        'family' => [78, ['0301', '0501']],
        'medical' => [74, ['0301', '0501']],
        'extension' => [111, ['0301', '0501']],
        'intensive' => [107, ['0301', '0501']],
        'professional' => [101, ['0301', '0501']],
        'commute' => [102, ['0501']],
        'meal' => [32, ['0301']],
        'bathing' => [99, ['0301', '0501']],
        'parenting' => [103, ['0301', '0501']],
        'independence' => [113, ['0501']],
    ];

    public function __construct(private NhifCsvExportService $csv) {}

    /** 確定済み: 作成済みの提出用ファイル（ZIP）から作る */
    public function fromExport(BillingExport $export): array
    {
        abort_unless($export->hasMatchingContents(), 409);
        $zip = new ZipArchive();
        abort_unless($zip->open(Storage::disk('local')->path($export->file_path)) === true, 404);
        $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $contents[] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $this->build($export->billingPeriod, $contents) + [
            'status' => 'confirmed',
            'export' => ['id' => $export->id, 'created_at' => $export->created_at, 'sha256' => $export->content_sha256, 'file_name' => $export->file_name],
        ];
    }

    /** Inspection never changes the submission scope or shows partial municipal totals. */
    public function draft(BillingPeriod $period): array
    {
        $scope=BillingClaimScope::eligible($period);
        $ids=$scope->claimChildIds;
        $all=$period->billingDetails()->pluck('child_id')->merge(\App\Models\UsageRecord::where('facility_id',$period->facility_id)
            ->where('date','like',$period->year_month.'%')->where('billing_target',true)->whereIn('status',['attended','absent_notice'])
            ->pluck('child_id'))->unique()->all();
        $names=\App\Models\Child::where('facility_id',$period->facility_id)->whereIn('id',$all)->pluck('name','id');
        $issues=[];
        foreach (array_diff($all,$ids) as $id) {
            $issues[]=['name'=>$names[$id]??'','what'=>'保留・今回の対象外','fixes'=>[]];
        }
        $blocked=static fn($e,$list)=>['status'=>'blocked','year_month'=>$period->year_month,'issues'=>$list,
            'issue'=>IssueCatalog::describe($e->issueCode,$e->issueValues,['month'=>$period->year_month])];
        try {
            if (!$ids) IssueCatalog::raise('details_empty',['month'=>$period->year_month]);
            $forms=$this->preview($scope);
        } catch (BillingIssueException $failure) {
            $good=[];
            foreach ($ids as $id) {
                $single=BillingClaimScope::select($period,[$id]);
                try {
                    $this->preview($single);
                    $good[]=$id;
                } catch (BillingIssueException $e) {
                    $context=['child_id'=>$id,'month'=>$period->year_month,'date'=>$e->issueValues['date']??null];
                    $issue=IssueCatalog::describe($e->issueCode,$e->issueValues,$context);
                    $certificate=$single->billingDetails()->first()?->recipient_certificate_id;
                    if ($certificate && in_array($e->issueCode,['nhif_decision_code_missing','nhif_decision_code_mismatch'],true)) {
                        $issue['fixes']=[['label'=>'支給決定の区分を確認','href'=>route('children.certificates.edit',[
                            'child'=>$id,'certificate'=>$certificate,'billing_month'=>$period->year_month,'inspection'=>1
                        ]).'#certificate-decision_service_code']];
                    }
                    $issues[]=['name'=>$names[$id]??'']+$issue;
                }
            }
            if (!$good || count($good)===count($ids)) return $blocked($failure,$issues);
            try {
                $forms=$this->preview(BillingClaimScope::select($period,$good));
            } catch (BillingIssueException $e) {
                return $blocked($e,$issues);
            }
        }
        if ($issues) $forms['invoices']=[];
        return $forms+['status'=>'draft','issues'=>$issues,'export'=>null];
    }

    private function preview(BillingPeriod $period): array
    {
        $paths=[];
        $csv=$this->csv->forInspection();
        try {
            $paths[]=$csv->generateBillingCsv($period);
            $paths[]=$csv->generatePerformanceRecordCsv($period);
            $paths[]=$csv->generateCapManagementCsv($period->facility_id,$period->year_month,$period->claimChildIds,$period->processingMonth);
            $contents=array_map(fn($p)=>(string)Storage::disk('local')->get($p),array_filter($paths));
            return $this->build($period,$contents);
        } finally {
            foreach (array_filter($paths) as $path) {
                Storage::disk('local')->delete($path);
                if (str_starts_with($path,'nhif-drafts/')) Storage::disk('local')->deleteDirectory(dirname($path));
            }
        }
    }

    private function build(BillingPeriod $period, array $contents): array
    {
        $data = [];
        foreach ($contents as $content) {
            array_push($data, ...$this->read($content));
        }
        $facility = $period->facility;
        $people = $this->people($period);
        $names = ServiceCodeMaster::query()->pluck('service_name', 'service_code')->all();
        $person = fn (string $cert, ?string $childKana = null, ?string $guardianKana = null) => $people[$cert] ?? ['child' => $childKana, 'guardian' => $guardianKana];

        $invoices = [];
        foreach ($this->rows($data, 'K112', '01') as $r) {
            $invoices[] = [
                'service_ym' => $r[2], 'municipality' => $r[3], 'amount' => (int) $r[5],
                'lines' => array_map(fn ($d) => ['type' => $d[6], 'count' => (int) $d[7], 'units' => (int) $d[8], 'total' => (int) $d[9], 'benefit' => (int) $d[10], 'copayment' => (int) $d[12], 'subsidy' => $d[13] ?? ''],
                    array_values(array_filter($this->rows($data, 'K112', '02'), fn ($d) => $d[3] === $r[3]))),
                'subtotal' => ['count' => (int) $r[6], 'units' => (int) $r[7], 'total' => (int) $r[8], 'benefit' => (int) $r[9], 'subsidy' => $r[12] ?? '', 'copayment' => (int) $r[11]],
                'grand' => ['count' => (int) $r[16], 'units' => (int) $r[17], 'total' => (int) $r[18], 'benefit' => (int) $r[19], 'subsidy' => $r[22] ?? '', 'copayment' => (int) $r[21]],
            ];
        }

        $statements = [];
        foreach ($this->group($data, 'K122') as $cert => $s) {
            $b = $s['01'][0];
            $statements[] = [
                'service_ym' => $b[2], 'municipality' => $b[3], 'certificate' => $cert, 'people' => $person($cert, $b[8], $b[7]),
                'area' => $b[9], 'cap' => $b[11], 'cap_facility' => $b[14], 'cap_result' => $b[15], 'cap_amount' => $b[16],
                'days' => array_map(fn ($d) => ['type' => $d[6], 'start' => $d[7], 'end' => $d[8], 'days' => $d[9]], $s['02'] ?? []),
                'lines' => array_map(fn ($d) => ['name' => $names[$d[6]] ?? '', 'code' => $d[6], 'units' => $d[7], 'count' => $d[8], 'total' => $d[9]], $s['03'] ?? []),
                'sums' => array_map(fn ($d) => [
                    'type' => $d[6], 'days' => $d[8], 'units' => $d[9], 'price' => $d[10] === '' ? '' : number_format(((int) $d[10]) / 1000, 2), 'total' => $d[12],
                    'tenth' => $d[13], 'copayment' => $d[14], 'cap_adjusted' => $d[15], 'adjusted' => $d[18] ?? '', 'cap_result' => $d[19] ?? '',
                    'decided' => $d[20] ?? '', 'benefit' => $d[21] ?? '', 'subsidy' => $d[24] ?? '',
                ], $s['04'] ?? []),
            ];
        }

        $records = [];
        foreach ($this->group($data, 'K611') as $cert => $s) {
            $b = $s['01'][0];
            $form = $b[6];
            $days = [];
            foreach ($s['02'] ?? [] as $d) {
                $day = (int) $d[8];
                $days[] = [
                    'day' => $day, 'weekday' => $this->weekday($b[2], $day),
                    'status' => ($d[35] ?? '') === '8' ? 'absent' : '', 'form' => $d[33] ?? '',
                    'start' => $this->time($d[13] ?? ''), 'end' => $this->time($d[14] ?? ''), 'hours' => $this->hours($d[15] ?? ''),
                    'pickup' => $d[20] ?? '', 'dropoff' => $d[21] ?? '',
                    'items' => array_map(fn ($c) => in_array($form, $c[1], true) ? ($d[$c[0] - 1] ?? '') : null, self::RECORD_COLUMNS),
                ];
            }
            $records[] = [
                'service_ym' => $b[2], 'certificate' => $cert, 'form' => $form, 'people' => $person($cert),
                'total_hours' => $this->hours($b[18] ?? ''), 'transport' => $b[33] ?? '', 'days' => $days,
            ];
        }

        $caps = [];
        $capNames = $this->csv->capFacilityNames($period->facility_id, $period->year_month);
        foreach ($this->group($data, 'K411') as $cert => $s) {
            $b = $s['01'][0];
            $caps[] = [
                'service_ym' => $b[2], 'category' => $b[3], 'municipality' => $b[4], 'certificate' => $cert, 'people' => $person($cert, $b[8], $b[7]),
                'cap' => $b[9], 'result' => $b[10], 'total' => $b[11], 'copayment' => $b[12], 'adjusted' => $b[13],
                'lines' => array_map(fn ($d) => ['no' => $d[6], 'facility' => $d[7], 'name' => $capNames[$d[7]] ?? '', 'total' => $d[8], 'copayment' => $d[9], 'adjusted' => $d[10]], $s['02'] ?? []),
            ];
        }

        return [
            'facility' => ['code' => $facility->facility_code, 'name' => $facility->name, 'address' => $facility->address, 'tel' => $facility->tel],
            'year_month' => $period->year_month,
            'invoices' => $invoices, 'statements' => $statements, 'records' => $records, 'caps' => $caps,
        ];
    }

    /** @return array<string, array{child: ?string, guardian: ?string}> 受給者証番号 => 氏名（電子請求データにない記載） */
    private function people(BillingPeriod $period): array
    {
        $out = [];
        $period->loadMissing('billingDetails.recipientCertificate', 'billingDetails.child.guardians');
        foreach ($period->billingDetails as $detail) {
            $cert = (string) ($detail->recipientCertificate?->certificate_number ?? '');
            $child = $detail->child;
            $guardian = $child?->guardians->firstWhere('pivot.is_primary', true) ?? $child?->guardians->first();
            if ($cert !== '') {
                $out[$cert] = ['child' => $child?->name, 'guardian' => $guardian?->name];
            }
        }
        return $out;
    }

    /** 交換情報（Shift_JIS・CRLF）を読み、データレコードの項目（項番1から）を返す */
    private function read(string $content): array
    {
        $utf8 = mb_convert_encoding($content, 'UTF-8', 'SJIS-win');
        $rows = array_map(fn ($l) => str_getcsv($l), array_values(array_filter(explode("\r\n", $utf8), fn ($l) => $l !== '')));
        return array_map(fn ($r) => array_slice($r, 2), array_values(array_filter($rows, fn ($r) => ($r[0] ?? null) === '2')));
    }

    private function rows(array $data, string $id, string $type): array
    {
        return array_values(array_filter($data, fn ($r) => ($r[0] ?? null) === $id && ($r[1] ?? null) === $type));
    }

    private function group(array $data, string $id): array
    {
        $out = [];
        foreach ($data as $row) {
            if (($row[0] ?? null) === $id) {
                $out[$id === 'K411' && $row[1] === '01' ? $row[6] : $row[5]][$row[1]][] = $row;
            }
        }
        return $out;
    }

    private function weekday(string $ym, int $day): string
    {
        return ['日', '月', '火', '水', '木', '金', '土'][(int) date('w', mktime(0, 0, 0, (int) substr($ym, 4, 2), $day, (int) substr($ym, 0, 4)))];
    }

    private function time(string $hhmm): string
    {
        return strlen($hhmm) === 4 ? substr($hhmm, 0, 2).':'.substr($hhmm, 2) : '';
    }

    /** 算定時間数（整数2桁＋小数2桁で設定した値）を時間で表示する */
    private function hours(string $scaled): string
    {
        return $scaled === '' ? '' : rtrim(rtrim(number_format(((int) $scaled) / 100, 2), '0'), '.');
    }
}
