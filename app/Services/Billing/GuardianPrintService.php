<?php

namespace App\Services\Billing;

use App\Models\{BillingDetail, BillingPeriod, Child, GuardianInvoice};
use Illuminate\Support\Facades\{File, Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class GuardianPrintService
{
    public const TYPES = [
        'performance' => '実績記録票', 'invoice' => '請求書',
        'receipt' => '領収書', 'proxy' => '代理受領額通知書',
    ];

    public function children(int $facilityId, string $month): array
    {
        $period = BillingPeriod::where('facility_id', $facilityId)->where('year_month', $month)->first();
        $ids = $period ? $period->billingDetails()->pluck('child_id')->all() : [];
        $ids = array_merge($ids, GuardianInvoice::where('facility_id', $facilityId)->where('year_month', $month)->pluck('child_id')->all());
        return $this->orderedChildren($facilityId, $ids)->map(fn ($child) => [
            'id' => $child->id, 'name' => $child->name,
        ])->values()->all();
    }

    private function orderedChildren(int $facilityId, array $ids)
    {
        return Child::where('facility_id', $facilityId)->whereIn('id', $ids)->get()
            ->sortBy(fn ($child) => [$child->name_kana ?: $child->name, $child->name, $child->id])->values();
    }

    /** Read-only preview, also recomputed before and after PDF generation. */
    public function describe(int $facilityId, array $input): array
    {
        $month = $input['year_month'];
        $ids = array_map('intval', $input['child_ids']);
        $children = $this->orderedChildren($facilityId, $ids);
        abort_if($children->count() !== count($ids), 403);
        $types = array_values(array_intersect(array_keys(self::TYPES), $input['types']));
        $period = BillingPeriod::where('facility_id', $facilityId)->where('year_month', $month)->first();
        $details = $period ? $period->billingDetails()->whereIn('child_id', $ids)->with([
            'child.guardians', 'billingPeriod.facility', 'recipientCertificate',
            'dailyServiceRecords.usageRecord', 'dailyServiceRecords.serviceCodeMaster', 'billingDetailLines',
        ])->get()->groupBy('child_id') : collect();
        $invoices = GuardianInvoice::where('facility_id', $facilityId)->where('year_month', $month)
            ->whereIn('child_id', $ids)->with('guardian')->get()->groupBy('child_id');
        $rows = []; $evidence = [$input['grouping'], $month, $period?->getRawOriginal(), $types];
        $guard = app(BillingCompletenessGuard::class);
        foreach ($children as $child) {
            $matches = $details->get($child->id, collect());
            $bills = $invoices->get($child->id, collect());
            $detail = $matches->first(); $invoice = $bills->first();
            $error = null;
            if (!$period || !in_array($period->status, ['confirmed', 'submitted', 'completed'], true)) {
                $error = '月次請求を確定してから出力してください。';
            } elseif ($matches->count() !== 1 || !$detail?->child) {
                $error = '対象月の請求明細を確認できません。';
            } else {
                try { $guard->assertDetail($detail); app(BillingWorkflow::class)->assertUpstream($facilityId,$month,$child->id); }
                catch (ValidationException $exception) { $error = collect($exception->errors())->flatten()->first(); }
            }
            $invoiceError = null;
            if ($invoice && $bills->count() === 1 && !$error) {
                if (!$invoice->guardian || !$detail->child->guardians->contains('id', $invoice->guardian_id)) {
                    $invoiceError = '請求書の宛先保護者を確認してください。';
                } else {
                    try { $guard->assertInvoice($invoice); }
                    catch (ValidationException $exception) { $invoiceError = collect($exception->errors())->flatten()->first(); }
                }
            }
            foreach ($types as $type) {
                $reason = $error; $status = $reason ? 'blocked' : 'ready';
                if (!$reason && in_array($type, ['invoice', 'receipt'], true)) {
                    if ($bills->count() !== 1) {
                        $status = 'blocked'; $reason = '利用者請求で対象月の請求書を生成してください。';
                    } elseif ($invoiceError) {
                        $status = 'blocked'; $reason = $invoiceError;
                    } elseif ($type === 'receipt' && (!in_array($invoice->payment_status, ['paid', 'partial'], true)
                        || !$invoice->paid_at || (int) $invoice->paid_amount <= 0)) {
                        $status = 'skipped'; $reason = '入金日・入金額のある領収書のみ出力します。';
                    }
                }
                if (!$reason && $type === 'proxy' && !app(BillingWorkflow::class)->canNotifyGrant($facilityId,$month,$child->id)) {
                    $status='skipped';$reason='国保連からの実際の入金確認後に発行します。';
                }
                $rows[] = ['child_id' => $child->id, 'name' => $child->name, 'type' => $type,
                    'label' => self::TYPES[$type], 'status' => $status, 'reason' => $reason,
                    'detail_id' => $detail?->id, 'invoice_id' => $invoice?->id];
            }
            $evidence[] = [$child->getRawOriginal(), $detail?->toArray(), $invoice?->toArray()];
        }
        if ($input['grouping'] === 'document') {
            $rank = array_flip(array_keys(self::TYPES)); $childRank = array_flip($children->pluck('id')->all());
            usort($rows, fn ($a, $b) => [$rank[$a['type']], $childRank[$a['child_id']]] <=> [$rank[$b['type']], $childRank[$b['child_id']]]);
        }
        return ['rows' => $rows, 'ready' => count(array_filter($rows, fn ($r) => $r['status'] === 'ready')),
            'skipped' => count(array_filter($rows, fn ($r) => $r['status'] === 'skipped')),
            'blocked' => count(array_filter($rows, fn ($r) => $r['status'] === 'blocked')),
            'token' => hash_hmac('sha256', serialize($evidence), config('app.key'))];
    }

    public function generate(int $facilityId, array $input): array
    {
        $preview = $this->describe($facilityId, $input);
        if (!hash_equals($preview['token'], $input['token'])) $this->fail('内容が変更されました。もう一度「印刷内容を確認」を押してください。');
        if ($preview['blocked']) $this->fail('出力できない資料があります。確認結果の理由を解消するか対象を変更してください。');
        if (!$preview['ready']) $this->fail('印刷できる資料がありません。対象児童・資料・入金記録を確認してください。');
        $directory = 'guardian-print/' . Str::uuid();
        $absolute = Storage::disk('local')->path($directory);
        File::makeDirectory($absolute, 0700, true);
        // Also clean up on a disconnected request or a fatal runtime failure.
        $filesystem = new \Illuminate\Filesystem\Filesystem();
        register_shutdown_function(static fn () => $filesystem->deleteDirectory($absolute));
        try {
            $paths = [];
            foreach ($preview['rows'] as $row) {
                if ($row['status'] !== 'ready') continue;
                $path = match ($row['type']) {
                    'performance' => app(PerformanceRecordPdfService::class)->generate(BillingDetail::findOrFail($row['detail_id']), $directory),
                    'invoice' => app(GuardianInvoicePdfService::class)->generateInvoice(GuardianInvoice::findOrFail($row['invoice_id']), $directory),
                    'receipt' => app(GuardianReceiptPdfService::class)->generate(GuardianInvoice::findOrFail($row['invoice_id']), $directory),
                    'proxy' => app(ProxyReceiptNoticePdfService::class)->generate(BillingDetail::findOrFail($row['detail_id']), $directory),
                };
                $paths[] = Storage::disk('local')->path($path);
                chmod(end($paths), 0600);
                gc_collect_cycles();
            }
            $target = $absolute . '/combined.pdf';
            $pages = app(GuardianPdfMerger::class)->merge($paths, $target);
            foreach ($paths as $path) unlink($path);
            if (!hash_equals($preview['token'], $this->describe($facilityId, $input)['token'])) {
                $this->fail('作成中に内容が変更されました。もう一度印刷内容を確認してください。');
            }
            return ['path' => $target, 'directory' => $absolute, 'pages' => $pages, 'documents' => $preview['ready'], 'skipped' => $preview['skipped']];
        } catch (\Throwable $exception) {
            File::deleteDirectory($absolute); throw $exception;
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['printing' => $message]);
    }
}
