<?php

namespace App\Services\Billing;

/**
 * Read-only work list. A row can have several independent findings, including
 * work outside the current workflow stage. Never use this list to authorize a write.
 */
final class BillingReview
{
    private const FIELDS = [
        'status'=>'出欠', 'check_in_time'=>'来所', 'check_out_time'=>'退所',
        'pickup_done'=>'迎え', 'dropoff_done'=>'送り', 'school_day'=>'学校日',
        'is_school_day'=>'実績の学校日', 'billing_target'=>'請求対象', 'service_type'=>'サービス',
    ];

    public static function differences(?array $before, array $after): array
    {
        if (!$before) return [];
        $old = collect($before[0] ?? [])->keyBy('id');
        $current = collect($after[0])->keyBy('id');
        $diff = [];
        foreach ($current->union($old) as $id => $record) {
            $date = $record['date'];
            if (!$old->has($id) || !$current->has($id)) {
                $diff[] = $date.($old->has($id) ? ' 実績の削除' : ' 実績の追加');
                continue;
            }
            foreach (self::FIELDS as $field => $label) {
                $from = $old[$id][$field] ?? null;
                $to = $current[$id][$field] ?? null;
                if ($from !== $to) $diff[] = "$date $label ".self::value($from).' → '.self::value($to);
            }
            if (($old[$id]['billing_context'] ?? null) !== ($current[$id]['billing_context'] ?? null)) {
                $diff[] = "$date 算定条件の変更";
            }
            if ($old[$id]['date'] !== $date) $diff[] = '利用日 '.$old[$id]['date'].' → '.$date;
        }
        $a = array_column($before[1] ?? [], 1);
        $b = array_column($after[1] ?? [], 1);
        foreach (array_diff($a, $b) as $day) $diff[] = "$day 送迎予定の削除";
        foreach (array_diff($b, $a) as $day) $diff[] = "$day 送迎予定の追加";
        return $diff;
    }

    private static function value(mixed $value): string
    {
        return match ($value) {
            null, '' => '未設定', true, 1 => 'あり', false, 0 => 'なし',
            'attended'=>'出席', 'absent'=>'欠席', 'absent_notice'=>'欠席連絡', 'cancel'=>'取消',
            'houday'=>'放課後等デイサービス', 'jidou'=>'児童発達支援',
            default => (string) $value,
        };
    }

    private static function actual(array $row, string $month): array
    {
        $items = [];
        $records = collect($row['actual']['snapshot'][0])->keyBy('id');
        foreach ($row['actual']['issues'] as $issue) {
            $date = $issue['date'];
            $record = $records->get($issue['record_id'] ?? null);
            if (!$record) {
                $items[] = ['key'=>"missing:$date",'kind'=>'fix','title'=>"$date 送迎予定あり・出欠の登録なし",
                    'missing'=>$date,
                    'link'=>'原簿と照合し出欠を登録'];
                continue;
            }
            foreach (BillingWorkflow::timeProblems($record) as $field => $message) {
                $items[] = ['key'=>"record:{$record['id']}:$field",'kind'=>'fix','title'=>"$date $message",
                    'detail'=>'出席　来所 '.self::value($record['check_in_time']).'　退所 '.self::value($record['check_out_time']),
                    'record'=>$record['id'],'field'=>$field,'link'=>self::FIELDS[$field].'時刻を照合して修正'];
            }
        }
        return $items;
    }

    public static function work(array $row, string $month, string $from, bool $canClose, array $sources): array
    {
        $id = $row['child_id'];
        $params = ['month'=>$month,'child_id'=>$id];
        $items = self::actual($row, $month);
        $actual = $row['actual'];
        if ($actual['changed']) {
            $items[] = ['key'=>'changed','kind'=>'check','title'=>'締め後の変更を再確認',
                'detail'=>implode(' ／ ', $row['differences']) ?: '変更箇所を特定できません。前回の原簿と照合してください。',
                'target'=>'actual','link'=>'前回と今回の実績を照合'];
        }
        foreach ($sources['guardian'] as $check) {
            if ($row['finalized'] || !($check['blocks'] || ($check['billing_target'] && $check['status']==='unconfirmed'))) continue;
            $date = $check['date'];
            $items[] = ['key'=>"guardian:$date",'kind'=>'check','blocking'=>$check['blocks'],
                'title'=>"$date 保護者の実績確認　".$check['label'],
                'href'=>route('billing.daily-records.index',$params+['guardian'=>'pending','guardian_date'=>$date])."#guardian-confirmations-$id-$date",
                'link'=>$check['blocks'] ? '相違と訂正後の確認を照合' : '確認状況を開く'];
        }
        foreach ($sources['returns'] as $case) {
            $waiting = $case->status === 'resubmitted';
            $items[] = ['key'=>'return:'.$case->id,'kind'=>$waiting?'external':'fix',
                'title'=>'返戻　'.$case->received_at?->format('Y-m-d').' '.$case->status_label,
                'detail'=>$case->return_reason,
                'href'=>route('billing.returns.index',$params+['case_id'=>$case->id]).'#return-'.$case->id,
                'link'=>$waiting?'再提出の回答を確認':'原明細と返戻理由を照合・再請求を準備'];
        }
        foreach ($sources['claims'] as $case) {
            $waiting = $case->status==='submitted' && !$case->needsSubmissionCheck();
            $items[] = ['key'=>'claim:'.$case->id,'kind'=>$waiting?'external':'check',
                'title'=>'過誤申立　'.$case->displayStatus(),'detail'=>$case->reason,
                'href'=>route('billing.error-claims.index',$params+['case_id'=>$case->id]).'#claim-'.$case->id,
                'link'=>$waiting?'提出先の回答を確認':'申立の原明細と提出・再請求の状況を確認'];
        }
        if ($row['invoice_correction']['open'] ?? false) {
            $items[] = ['key'=>'correction:'.$row['invoice_id'],'kind'=>'check','title'=>'入金後訂正　差額 '.$row['invoice_correction']['balance'].'円',
                'href'=>route('billing.board.invoice-correction',$row['invoice_id']).'#correction-operation','link'=>'原請求・通知・精算状況を照合'];
        }
        foreach ($row['tasks'] as $task) {
            if ($task['done']) continue;
            $canRecord = $task['can_record'] || $task['stale'];
            $items[] = ['key'=>'cap:'.$task['key'],'kind'=>($task['stale'] || isset($task['allocation_issue']))?'check':(($task['waiting']??false)?'external':($canRecord?'ready':'check')),
                'title'=>'上限管理　'.($task['party_name']??'').' '.$task['label'],
                'detail'=>$task['stale_reason']??$task['reason']??null,'target'=>$canRecord && $task['action']!=='setup'?'cap-'.$task['key']:'role',
                ...(!$canRecord && $task['action']!=='setup' ? ['href'=>route('billing.cap-management.index',$params).'#cap-'.$id] : []),
                'link'=>'書類と記録条件を照合'];
        }
        if ($row['acceptance']['needed']) $items[] = ['key'=>'receipt','kind'=>'check','title'=>'受付結果が未記録','target'=>'receipt','link'=>'受付結果の記録欄へ'];
        if ($row['overpayment']) $items[] = ['key'=>'overpayment','kind'=>'check','title'=>'保護者の過入金 '.$row['overpayment'].'円',
            'href'=>route('billing.board.payment-review',$row['invoice_id']),'link'=>'保護者の入金履歴を照合'];
        if (!$canClose && !$actual['done'] && !$row['finalized'] && $row['state']!=='no_claim') {
            $items[] = ['key'=>'opening','kind'=>'date','title'=>"$from から締められます" ];
        }
        if ($row['interoffice_alerts']) {
            $items[] = ['key'=>'interoffice','kind'=>'check','title'=>'他事業所との照合 '.$row['interoffice_alerts'].'件',
                'href'=>route('billing.interoffice-review.index',$params),'link'=>'他事業所の実績・書類と照合'];
        }
        if ($row['reduction_unready']) {
            $items[] = ['key'=>'reduction','kind'=>'check','title'=>'減算の適用根拠が未確認',
                'href'=>route('billing.reductions.index',$params+['service_type'=>$row['service_type']]),'link'=>'適用期間と算定根拠を確認'];
        }
        if ($row['transport_alerts']) foreach ($sources['transport'] as $leg) {
            $date = $leg['date'];
            $direction = $leg['direction'];
            $items[] = ['key'=>"transport:$date:$direction",'kind'=>'check',
                'title'=>($date ?: $month).' 送迎 '.($direction==='pickup'?'迎え':'送り').'　'.count($leg['alerts']).'件',
                'href'=>route('billing.daily-records.index',$params+['transport'=>'alerts'])."#leg-$id-$date-$direction",
                'link'=>'予定・運行記録・加算を照合'];
        }
        if ($row['extension_alerts']) foreach ($sources['extension'] as $day) {
            foreach ($day['issues'] as $code) {
                $date = $day['date'] ?: $month;
                $items[] = ['key'=>"extension:$date:$code",'kind'=>'check','title'=>IssueCatalog::message($code,['date'=>$date]),
                    'href'=>route('billing.extension-support.index',$params+['usage_id'=>$day['usage_id']])."#extension-$id-$date",
                    'link'=>'延長支援の実施と計画を照合'];
            }
        }
        $professional = BillingGuide::all()['ui']['preflight']['findings']['professional'];
        foreach ($sources['professional'] as $day => $code) {
            $items[] = ['key'=>"professional:$day:$code",'kind'=>'check','title'=>"$day 専門的支援　".($professional[$code]??'実施記録と請求を確認'),
                'href'=>route('billing.professional-support.index',$params).'#professional-'.$day,'link'=>'支援記録と請求を照合'];
        }
        foreach ($sources['reservation'] as $day) {
            if (!in_array($day['status'],ReservationAttendanceReview::ATTENTION,true)) continue;
            $date = $day['date'];
            $items[] = ['key'=>"reservation:$date",'kind'=>'check','title'=>"$date 予約と利用実績　".(BillingGuide::all()['ui']['preflight']['findings']['reservation'][$day['status']]??'要確認'),
                'href'=>route('billing.reservation-review.index',$params)."#reservation-$id-$date",'link'=>'予約・実績と理由を照合'];
        }
        return $items;
    }

    public static function present(array $row, string $month, bool $canClose, BillingBoardRemedies $remedies, $certificates): array
    {
        $state = $row['state'];
        $row['kind'] = match ($state) {
            'actual_error','calculation_error','output_error','rejected','resubmission'=>'fix',
            'actual'=>!$canClose ? 'date' : ($row['actual']['changed']?'check':'ready'),
            'cap_wait'=>collect($row['work'])->contains(fn($w)=>str_starts_with($w['key'],'cap:') && $w['kind']==='ready') ? 'ready' : ($row['cap_allocation_review']?'check':'external'),
            'unpaid','grant_wait','resubmission_wait'=>'external',
            'correction_wait'=>($row['correction']?->status==='accepted'?'check':'external'),
            'complete','no_claim'=>$row['overpayment']?'check':'done',
            'guardian_review','correction','certificate','invoice_correction','held'=>'check',
            default=>'ready',
        };
        if (in_array($row['kind'], ['done','external'], true) && in_array('fix', array_column($row['work'],'kind'), true)) {
            $row['kind'] = 'fix';
        }
        $row['diagnostics'] = [];
        foreach (collect($row['output_issues'])->sortBy(fn($item)=>$item['blocks']!=='submission') as $issue) {
            $candidate = $row;
            $candidate['issue'] = $issue;
            // Rebuild each remedy with the child's current hold permission and invoice.
            // Keep the validator's severity, including advisory notices.
            $candidate['issue'] = IssueCatalog::forRow($candidate, $month);
            $candidate['issue']['blocks'] = $issue['blocks'];
            $row['diagnostics'][] = $remedies->enrich($candidate,$month,$certificates)['issue'];
        }
        if (!$row['output_issues'] && $row['issue']) {
            $issue = $row['issue'];
            if ($state==='actual_error') {
                $first = $row['work'][0];
                $issue['what'] = $first['title'];
                $issue['why'] = '出席時刻や出欠は請求の根拠です。原簿に基づき該当する欄だけを直してください。';
                $issue['fixes'] = [array_intersect_key($first,array_flip(['href']))+[
                    'action'=>'detail','label'=>$first['link'],'when'=>$first['detail']??'予定だけでは出席を確定できません。']];
            }
            if ($state==='rejected' && $row['detail_id']) {
                $issue['fixes'] = [['label'=>'提出した明細を確認','when'=>'受付システムのエラーと照合してください。返戻や過誤とは別の処理です。',
                    'href'=>route('billing.details.show',$row['detail_id'])]];
            }
            if ($state==='actual' && !$canClose) {
                $issue['what'] = '締め開始待ち　'.(collect($row['work'])->firstWhere('key','opening')['title'] ?? '締め開始日を確認してください。');
                $issue['after'] = '相違がなければ変更は不要です。保護者の確認状況も別に確認してください。';
            }
            $row['diagnostics'][] = $issue;
        }
        // Keep the legacy single diagnostic consistent with the first visible one.
        if ($row['issue'] && $row['diagnostics']) $row['issue'] = $row['diagnostics'][0];
        unset($row['output_issues']);
        return $row;
    }
}
