<?php

namespace App\Services\Billing\Nhif;

use App\Models\BillingPeriod;
use App\Models\ServiceCodeMaster;
use Illuminate\Support\Facades\Storage;

/**
 * 提出用CSVの最終照合（請求前の3段階の確認の3段目）。
 *
 * 生成したファイルを読み直し、帳票間（請求書・明細書・実績記録票・上限額管理結果票）と、元データ（明細・確定時点の根拠）を照合する。
 * 一致しない場合は ZIP を作らない。項番はインタフェース仕様書 事業所編の各レコードの項番（1始まり）。
 */
class SubmissionReconciler
{
    /** 照合項目の表示名（画面の「何が一致しないか」） */
    private const CHECKS = [
        'structure' => 'ファイルのレコード件数・通番',
        'invoice_count' => '請求書の件数と明細書の枚数',
        'invoice_units' => '請求書の単位数と明細書の合計単位数',
        'invoice_amount' => '請求書の費用合計・請求額と明細書の合計',
        'invoice_copayment' => '請求書の利用者負担額と明細書の合計',
        'statement_units' => '明細書の明細行の単位数と合計単位数',
        'statement_summary' => '明細書の集計欄と基本情報（日数・単位数・金額）',
        'statement_contract' => '明細書の契約情報',
        'statement_source' => '明細書と請求データ（単位数・金額・日数・サービスコード）',
        'statement_certificate' => '明細書の受給者証番号・市町村番号と確定時点の根拠',
        'record_missing' => '明細書に対応する実績記録票',
        'record_days' => '実績記録票の利用日と明細書の利用日数',
        'record_hours' => '実績記録票の算定時間数の合計',
        'record_additions' => '実績記録票の加算の回数と明細書の回数',
        'record_certificate' => '実績記録票と明細書の受給者証番号・市町村番号',
        'cap_totals' => '上限額管理結果票の合計と事業所ごとの明細',
        'cap_statement' => '上限額管理結果票と明細書の管理結果・管理結果額',
    ];

    public function __construct(private PerformanceRecordMap $map, private NhifClaimBasis $basis)
    {
    }

    /**
     * @return list<array{code: string, values: array{check: string}, child_id: ?int, certificate_number: ?string}>
     */
    public function reconcile(BillingPeriod $period, string $billingPath, string $performancePath, ?string $capPath): array
    {
        $issues = [];
        $billing = $this->read($billingPath, $issues);
        $records = $this->read($performancePath, $issues);
        $cap = $capPath === null ? [] : $this->read($capPath, $issues);

        $byCert = [];
        foreach ($period->billingDetails as $detail) {
            $detail->setRelation('billingPeriod', $period);
            $cert = $this->basis->forExport($detail)['certificate']['certificate_number'] ?? null;
            $byCert[(string) $cert] = $detail;
        }

        // ── 請求書（K112）と明細書（K122）
        $statements = $this->group($billing, 'K122');
        foreach ($this->rows($billing, 'K112', '01') as $invoice) {
            $municipality = $invoice[3];
            $in = array_filter($statements, fn ($s) => isset($s['01']) && $s['01'][0][3] === $municipality);
            $sum = fn (int $item) => array_sum(array_map(fn ($s) => (int) $s['01'][0][$item - 1], $in));
            $this->expect($issues, (int) $invoice[6] === count($in) && (int) $invoice[16] === count($in), 'invoice_count');
            $this->expect($issues, (int) $invoice[7] === $sum(20) && (int) $invoice[17] === $sum(20), 'invoice_units');
            $this->expect($issues, (int) $invoice[8] === $sum(21) && (int) $invoice[18] === $sum(21)
                && (int) $invoice[5] === $sum(28) && (int) $invoice[9] === $sum(28) && (int) $invoice[19] === $sum(28), 'invoice_amount');
            $this->expect($issues, (int) $invoice[11] === $sum(27) && (int) $invoice[21] === $sum(27), 'invoice_copayment');
        }
        $invoiced = array_sum(array_map(fn ($r) => (int) $r[6], $this->rows($billing, 'K112', '01')));
        $this->expect($issues, $invoiced === count($statements), 'invoice_count');

        foreach ($statements as $certNo => $s) {
            $detail = $byCert[$certNo] ?? null;
            $child = $detail?->child_id;
            $head = $s['01'][0] ?? null;
            $days = $s['02'][0] ?? null;
            $summary = $s['04'][0] ?? null;
            if ($head === null || $days === null || $summary === null) {
                $this->expect($issues, false, 'statement_summary', $child, $certNo);
                continue;
            }
            $lines = $s['03'] ?? [];
            $this->expect($issues, array_sum(array_map(fn ($l) => (int) $l[9], $lines)) === (int) $head[19]
                && array_reduce($lines, fn ($ok, $l) => $ok && (int) $l[7] * (int) $l[8] === (int) $l[9], true), 'statement_units', $child, $certNo);
            $this->expect($issues, (int) $summary[9] === (int) $head[19] && (int) $summary[12] === (int) $head[20]
                && (int) $summary[8] === (int) $days[9] && (int) $summary[21] === (int) $head[27], 'statement_summary', $child, $certNo);
            $contract = $s['05'][0] ?? null;
            $this->expect($issues, $contract !== null && $contract[6] !== '' && (int) $contract[7] > 0 && $contract[8] !== '' && $contract[10] !== '', 'statement_contract', $child, $certNo);

            if ($detail === null) {
                $this->expect($issues, false, 'statement_certificate', null, $certNo);
                continue;
            }
            $basis = $this->basis->forExport($detail);
            $this->expect($issues, (string) $basis['certificate']['municipality_code'] === $head[3] && (string) $basis['decision_service_code'] === ($contract[6] ?? null), 'statement_certificate', $child, $certNo);
            $source = $detail->billingDetailLines->map(fn ($l) => $l->service_code.':'.(int) $l->count.':'.(int) $l->total_units)->sort()->values()->all();
            $written = collect($lines)->map(fn ($l) => $l[6].':'.(int) $l[8].':'.(int) $l[9])->sort()->values()->all();
            $this->expect($issues, (int) $head[19] === (int) $detail->total_units && (int) $head[20] === (int) $detail->total_amount
                && (int) $head[27] === (int) $detail->insurance_amount && (int) $days[9] === (int) $detail->total_days && $source === $written, 'statement_source', $child, $certNo);
        }

        // ── 実績記録票（K611）と明細書
        $performance = $this->group($records, 'K611');
        $this->expect($issues, array_keys($performance) == array_keys($statements) || count(array_diff_key($statements, $performance)) === 0, 'record_missing');
        foreach ($statements as $certNo => $s) {
            $detail = $byCert[$certNo] ?? null;
            $child = $detail?->child_id;
            $record = $performance[$certNo] ?? null;
            if ($record === null || !isset($record['01'])) {
                $this->expect($issues, false, 'record_missing', $child, $certNo);
                continue;
            }
            $base = $record['01'][0];
            $daily = $record['02'] ?? [];
            $this->expect($issues, $base[3] === $s['01'][0][3] && $base[5] === (string) $certNo, 'record_certificate', $child, $certNo);
            $attended = array_filter($daily, fn ($d) => $d[35] !== '8');
            $this->expect($issues, count($attended) === (int) $s['02'][0][9], 'record_days', $child, $certNo);
            $this->expect($issues, array_sum(array_map(fn ($d) => (int) $d[15], $daily)) === (int) $base[18], 'record_hours', $child, $certNo);
            if ($detail !== null) {
                $this->expect($issues, $this->additionsMatch($s['03'] ?? [], $base, $daily, $detail, $period->year_month), 'record_additions', $child, $certNo);
            }
        }

        // ── 上限額管理結果票（K411）
        foreach ($this->group($cap, 'K411') as $certNo => $c) {
            $head = $c['01'][0] ?? null;
            $rows = $c['02'] ?? [];
            if ($head !== null && $head[3] === CapResultRevision::CANCEL) {
                // 取消は基本情報レコードのみ（事業所編 2.1.3.4 (7)③）
                $this->expect($issues, $rows === [], 'cap_totals', $byCert[$certNo]?->child_id ?? null, $certNo);
                continue;
            }
            if ($head === null || $rows === []) {
                $this->expect($issues, false, 'cap_totals', null, $certNo);
                continue;
            }
            $sum = fn (int $item) => array_sum(array_map(fn ($r) => (int) $r[$item - 1], $rows));
            $this->expect($issues, (int) $head[11] === $sum(9) && (int) $head[12] === $sum(10) && (int) $head[13] === $sum(11)
                && (int) $head[13] <= (int) $head[9], 'cap_totals', $byCert[$certNo]?->child_id ?? null, $certNo);
            $statement = $statements[$certNo]['01'][0] ?? null;
            if ($statement !== null && $statement[15] !== '') {
                $own = array_values(array_filter($rows, fn ($r) => $r[7] === $statement[4]));
                $this->expect($issues, $statement[15] === $head[10] && $own !== [] && (int) $own[0][10] === (int) $statement[16], 'cap_statement', $byCert[$certNo]?->child_id ?? null, $certNo);
            }
        }

        return $this->unique($issues);
    }

    /** 明細書の加算の回数と、実績記録票の日ごとの欄・基本情報の回数を、加算の集計方法ごとに照合する */
    private function additionsMatch(array $lines, array $base, array $daily, $detail, string $month): bool
    {
        $form = PerformanceRecordMap::FORM_TYPES[$detail->service_type] ?? '';
        $masters = $detail->billingDetailLines->keyBy('service_code');
        $counts = [];
        foreach ($lines as $line) {
            $class = $this->map->classify($masters->get($line[6])?->serviceCodeMaster ?? ServiceCodeMaster::where('service_code', $line[6])->first(), $form);
            if ($class['kind'] !== null) {
                $counts[$class['kind']] = ($counts[$class['kind']] ?? 0) + (int) $line[8];
            }
        }
        foreach (PerformanceRecordMap::table() as $row) {
            if (!in_array($form, $row['forms'], true) || in_array($row['aggregate'], ['none', 'base'], true)) {
                continue;
            }
            $expected = $counts[$row['kind']] ?? 0;
            [$dayTotal, $baseTotal] = match ($row['aggregate']) {
                'one_way' => [array_sum(array_map(fn ($d) => (int) $d[20] + (int) $d[21], $daily)), (int) $base[33]],
                'status' => [count(array_filter($daily, fn ($d) => $d[35] === '8')), null],
                'count' => [array_sum(array_map(fn ($d) => (int) $d[$row['detail'] - 1], $daily)), (int) $base[$row['base'] - 1]],
                default => [count(array_filter($daily, fn ($d) => $d[$row['detail'] - 1] !== '')), (int) $base[$row['base'] - 1]],
            };
            if ($dayTotal !== $expected || ($baseTotal !== null && $baseTotal !== $expected)) {
                return false;
            }
        }
        return true;
    }

    /** @return list<array<int, string>> データレコードのデータ部（項番1=index0） */
    private function read(string $path, array &$issues): array
    {
        $utf8 = mb_convert_encoding((string) Storage::disk('local')->get($path), 'UTF-8', 'SJIS-win');
        $lines = array_values(array_filter(explode("\r\n", $utf8), fn ($l) => $l !== ''));
        $rows = array_map(fn ($l) => str_getcsv($l), $lines);
        $control = $rows[0] ?? [];
        $end = end($rows) ?: [];
        $data = array_slice($rows, 1, -1);
        $sequential = true;
        foreach ($rows as $i => $row) {
            $sequential = $sequential && (int) ($row[1] ?? 0) === $i + 1;
        }
        $this->expect($issues, ($control[0] ?? null) === '1' && ($end[0] ?? null) === '3' && (int) ($control[3] ?? -1) === count($data)
            && $sequential && array_reduce($data, fn ($ok, $r) => $ok && $r[0] === '2', true), 'structure');
        return array_map(fn ($r) => array_slice($r, 2), $data);
    }

    private function rows(array $data, string $id, string $type): array
    {
        return array_values(array_filter($data, fn ($r) => ($r[0] ?? null) === $id && ($r[1] ?? null) === $type));
    }

    /** @return array<string, array<string, list<array<int,string>>>> 受給者証番号 => レコード種別 => レコード */
    private function group(array $data, string $id): array
    {
        $out = [];
        // 受給者証番号: K411 基本情報は項番7、それ以外は項番6
        foreach ($data as $row) {
            if (($row[0] ?? null) !== $id) {
                continue;
            }
            $cert = $id === 'K411' && $row[1] === '01' ? $row[6] : $row[5];
            $out[$cert][$row[1]][] = $row;
        }
        return $out;
    }

    private function expect(array &$issues, bool $ok, string $check, ?int $child = null, ?string $cert = null): void
    {
        if (!$ok) {
            $issues[] = ['code' => 'nhif_reconcile_mismatch', 'values' => ['check' => self::CHECKS[$check]], 'child_id' => $child, 'certificate_number' => $cert, 'check' => $check];
        }
    }

    private function unique(array $issues): array
    {
        $out = [];
        foreach ($issues as $issue) {
            $out[$issue['check'].'|'.$issue['certificate_number']] ??= $issue;
        }
        return array_values($out);
    }
}
