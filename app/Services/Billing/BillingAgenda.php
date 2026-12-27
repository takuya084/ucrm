<?php

namespace App\Services\Billing;

use App\Models\BillingPreflightRecord;
use App\Models\Facility;
use Illuminate\Support\Str;

/**
 * Read-only projection for the board GET. No write handler trusts this order,
 * accepts a recommendation as evidence or changes an eligibility decision.
 */
final class BillingAgenda
{
    private const ACTIONS = [
        'close' => ['actual', 40, '出欠・来所・退所を原簿と照合し、一致する児童の実績を締めます。まだ金額は確定しません。'],
        'calculate' => ['calculation', 42, '締めた実績から金額を計算します。提出前に内容を確認できます。'],
        'prepare' => ['submission', 52, '金額と対象を最終確認します。確定後の修正には訂正手続きが必要です。ZIPの作成だけでは送信されません。'],
        'send' => ['submission', 35, '下のZIPを取得し、電子請求受付システムで送信します。送信控えがあるときだけ日付を記録します。'],
        'invoice' => ['guardian_invoice', 58, '受付結果を確認してから、保護者に渡す請求書を作ります。配布は別の作業です。'],
        'deliver' => ['guardian_invoice', 60, '児童別の請求書と宛先を確認し、実際に渡した分だけ配布日を記録します。'],
        'proxy' => ['proxy', 62, '国保連から受け取った金額を通知書で照合し、保護者に渡した後に記録します。'],
    ];

    public function project(array $board, int $facility, ?int $focus, bool $admin): array
    {
        $month = $board['month'];
        if ($focus && ! collect($board['rows'])->contains('child_id', $focus)) {
            $focus = null;
        }
        $today = now('Asia/Tokyo')->startOfDay();
        $pending = [];
        $waiting = [];
        $alerts = [];
        $groups = [];
        $blocked = $board['office_issues'] || collect($board['office_notices'])->contains('blocks_submission', true);
        $checks = $this->preflight($board, $facility);
        $board['common'] = BillingFocus::common(array_column($checks, 'assessment'), $month);
        $new = fn ($key, $stage, $rank, $title, $why, $button, $mode, $extra = []) => $extra + compact('key', 'stage', 'rank', 'title', 'why', 'button', 'mode') + ['month' => $month];
        $put = function (array $task) use (&$pending, &$waiting, &$alerts, $today, $month) {
            $date = $task['due'] ?? null;
            $task['urgent'] = $date && $date <= $today->copy()->addDays(2)->toDateString();
            if ($task['urgent']) {
                $task['rank'] = max(1, $task['rank'] - 8);
            }
            // A notice from a different month must not replace this month's waiting or completion.
            if ($task['month'] !== $month) {
                $alerts[] = $task;

                return;
            }
            if (! empty($task['critical']) || $task['urgent']) {
                $alerts[] = $task;
            }
            if (isset($task['wait'])) {
                $waiting[] = $task;
            } else {
                $pending[] = $task;
            }
        };
        if ($blocked) {
            $issue = $board['office_issues'][0] ?? null;
            $setting = $issue && ! isset($issue['date']);
            $href = $issue['issue']['fixes'][0]['href'] ?? null;
            $task = $new('office', 'submission', 0, '提出を止めている事業所の問題',
                $issue['message'] ?? '職員配置の根拠と実際の勤務を照合し、判断と理由を記録してください。',
                BillingGuide::text(! $issue ? 'notice_open' : ($setting ? 'php_60c58f111d' : 'php_cd2b9e0d39')),
                $issue ? 'link' : 'notices', ['critical' => true, 'due' => $board['deadline'], 'href' => $href ?: ($setting ? route('facility.edit') : route('shifts.index', ['year' => (int) substr($month, 0, 4)]).'#shift-month-'.(int) substr($month, 5, 2))]);
            if ($setting && ! $admin) {
                $task['wait'] = 'external';
                $task['why'] = '事業所の管理者に設定の修正を依頼してください。';
                $task['button'] = null;
            }
            $put($task);
        }
        $complete = 0;
        foreach ($board['rows'] as &$row) {
            $id = $row['child_id'];
            $base = ['child' => $id, 'name' => $row['display_name']];
            $state = $row['state'];
            $action = $row['action'];
            $due = ['due' => $board['deadline']];
            $list = [];
            $row['reference_tasks'] = [];
            $row['reviewed'] = $checks[$id]['recorded'] ?? false;
            $check = $checks[$id] ?? null;
            if ($state === 'ready' && !$check) {
                $row['label'] = '照合結果なし';
            }
            if ($blocked && $state === 'ready') {
                $row['label'] = $board['office_issues'] ? '事業所設定待ち' : '事業所の確認待ち';
                // 事業所の問題は作業リストに1件だけ出す。児童の行では繰り返さない
                $row['office_wait'] = true;
            }
            $row['assessment_level'] = $check['level'] ?? null;
            $row['preflight'] = $check ? ['level' => $check['level'], 'recorded' => $check['recorded'], 'unverified' => $check['unverified'],
                'areas' => $check['areas'], 'basis' => $check['assessment']['basis'],
                'items' => BillingAcknowledgement::items($check['assessment'])] : null;
            if ($check && $action === 'prepare' && !$blocked) {
                $row['label'] = match ($check['level']) {
                    'blocked' => '提出保留',
                    'unknown','review' => '照合事項あり',
                    default => $row['reviewed'] ? '照合済' : '自動検査済',
                };
            }
            if (!empty($row['household_pending']) && $row['flow_stage']==='cap') {
                $row['label']=($row['household_status'] ?? null) === 'managed' ? '世帯の調整待ち' : '世帯確認待ち';
            }
            foreach ($row['work'] as $item) {
                $key = $item['key'];
                $type = explode(':', $key)[0];
                $wait = $item['kind'] === 'external';
                $extra = $base + ['item' => $item];
                $rank = self::order($item);
                // A reviewed preflight suppresses recommendations, not the underlying
                // evidence or day-specific links in the corresponding stage.
                if ($row['reviewed'] && $rank >= 70 && ! in_array($type, ['opening', 'reduction'], true)) {
                    $stage = match ($type) {
                        'professional', 'extension' => 'calculation',
                        'interoffice' => 'cap',
                        default => 'actual',
                    };
                    $row['reference_tasks'][] = $new($key, $stage, $rank, $item['title'], $item['detail'] ?? $item['title'],
                        $item['link'] ?? null, 'work', $extra);
                    continue;
                }
                if ($state === 'no_claim' && $rank >= 70) {
                    continue;
                }
                $stage = 'actual';
                $why = $item['detail'] ?? '原簿と照合し、相違がある場合だけ修正します。';
                if ($type === 'opening') {
                    $list[] = $new($key, 'actual', 99, $item['title'], '開始日までは照合だけ進められます。', null, 'wait', $base + ['wait' => 'date']);

                    continue;
                }
                if (in_array($type, ['record', 'missing'], true)) {
                    if ($row['finalized']) {
                        $extra['wait'] = 'external';
                        $why = '確定済みです。原請求と訂正の必要性を責任者と確認してください。';
                    } else {
                        $why = ($item['detail'] ?? '送迎予定だけでは出欠は決まりません。').'　原簿で確認できる内容だけを登録します。';
                    }
                    $extra += ['critical' => true] + $due;
                } elseif (in_array($type, ['return', 'claim', 'correction', 'overpayment', 'receipt'], true)) {
                    $stage = match ($type) {
                        'correction','overpayment' => 'guardian_payment',default => 'acceptance'
                    };
                    $why = match ($type) {
                        'receipt' => '電子請求受付システムの受付結果を照合します。結果が届くまでは記録しません。',
                        'overpayment','correction' => '元の入金を消さず、請求額、通知、返金・追徴の事実を照合します。',
                        default => $why.'　通知・控えで対象と期限を照合します。',
                    };
                    $extra['critical'] = ! $wait && $type !== 'receipt';
                    if ($type === 'receipt' && $state === 'rejected') {
                        continue;
                    }
                } elseif ($type === 'cap') {
                    if (! $row['calculated'] && $state !== 'cap_wait') {
                        continue;
                    }
                    $stage = 'cap';
                    $source = collect($row['tasks'])->firstWhere('key', substr($key, 4));
                    $extra['due'] = str_starts_with($source['action'] ?? '', 'list') ? $row['list_deadline'] : $row['result_deadline'];
                    $why = $item['detail'] ?? '相手先と対象月を照合し、実際に受領・送付した書類だけを記録します。';
                    if (! $wait && $item['kind'] !== 'ready' && ! isset($item['href']) && ($item['target'] ?? '') !== 'role') {
                        $rank = 48;
                    }
                } elseif ($type === 'guardian') {
                    $why = ! empty($item['blocking']) ? '保護者との相違があるため確定できません。訂正後にもう一度確認します。' : '時刻の入力不備とは別です。保護者による確認の事実と方法が分かる分だけ記録します。';
                    $extra['critical'] = ! empty($item['blocking']);
                    if (! $extra['critical']) {
                        $rank = 68;
                    }
                } elseif (in_array($type, ['professional', 'extension', 'reduction', 'interoffice'], true)) {
                    $stage = $type === 'interoffice' ? 'cap' : 'calculation';
                    if ($type === 'reduction') {
                        $rank = 15;
                        $extra['critical'] = true;
                    }
                    $why = '算定根拠と実施記録を照合します。資料がなければ担当者に確認してください。';
                }
                if ($wait) {
                    $extra['wait'] = 'external';
                }
                $title = $item['title'];
                if (in_array($type, ['return', 'claim'], true) && ! empty($item['detail'])) {
                    $title .= '　'.Str::limit($item['detail'], 48);
                }
                $list[] = $new($key, $stage, $rank, $title, $why, $item['link'] ?? null, 'work', $extra);
            }
            if ($row['on_hold']) {
                $list[] = $new('held', 'actual', 65, '保留理由を照合', $row['reason'] ?: '再開条件が整ったときだけ解除します。', '保留の内容を見る', 'row', $base + ['target' => 'hold']);
            } elseif (in_array($state, ['calculation_error', 'output_error', 'certificate', 'rejected'], true)) {
                foreach ($row['diagnostics'] as $i => $issue) {
                    if (($issue['blocks'] ?? null) === 'warning') {
                        continue;
                    }
                    $household = ($issue['code'] ?? '') === 'nhif_household_pending';
                    $list[] = $new('issue:'.$i, ($state === 'output_error' && !$household ? 'submission' : $row['flow_stage']) ?? 'calculation', 7, $issue['what'], $issue['why'], '修正箇所を確認する', 'issue', $base + ['index' => $i, 'critical' => true, 'code'=>$issue['code']??null, 'short'=>$issue['title']??null, 'direct'=>$issue['direct']??null] + $due);
                }
            } elseif (in_array($action, ['payment', 'grant'], true)) {
                $parent = $action === 'payment';
                $list[] = $new($action, $parent ? 'guardian_payment' : 'grant', 80, $parent ? '保護者からの入金待ち' : '国保連からの入金待ち',
                    $parent ? '入金記録と請求書を照合してください。' : '振込通知と国保連の請求額を照合してください。',
                    $parent ? '保護者の入金を照合' : '国保連の入金を照合', 'row', $base + ['target' => $action, 'wait' => 'external']);
            } elseif (isset(self::ACTIONS[$action]) && ! ($action === 'close' && ! $board['close_available']) && ! ($action === 'prepare' && $blocked)) {
                [$stage,$rank,$why] = self::ACTIONS[$action];
                // 総合チェックで止めている項目（完全性検査と同じ条件）がある児童だけ、修正先を作業にする。
                // 止めない確認（未確認・要確認）は確定の確認画面で一覧にし、児童ごとの照合訪問を必須にしない。
                if (($checks[$id]['blocked'] ?? false) && $action === 'prepare') {
                    $check = $checks[$id];
                    $list[] = $new('preflight', 'submission', 8, $check['first']['message'] ?? '総合チェックの要修正', $check['why'],
                        '修正する', 'link', $base + $due + ['href' => $check['first']['href'] ?? route('billing.board.preflight', ['month' => $month, 'child_id' => $id]),
                            'critical' => true, 'short' => ($check['first']['area'] ?? '総合チェック').'の不一致', 'direct' => $check['first']['href'] ?? null]);
                }
                $label = BillingGuide::text(self::LABELS[$action]);
                $entry = $new($action, $stage, $rank, $label, $why, $label, 'action', $base + ['ids' => [$id]] + (in_array($action, ['prepare', 'send'], true) ? $due : []));
                if (! ($checks[$id]['blocked'] ?? false) && ! (in_array($action, ['invoice', 'deliver'], true) && $row['acceptance']['needed'])) {
                    $list[] = $entry;
                }
            }
            usort($list, self::compare(...));
            $row['steps'] = $list;
            $row['lead'] = collect($list)->first(fn ($t) => ! isset($t['wait'])) ?? ($list[0] ?? null);
            if ($row['lead']) {
                $row['steps'] = array_values(array_filter($list, fn ($t) => $t['key'] !== $row['lead']['key']));
            }
            if ($focus && $id !== $focus) {
                continue;
            }
            if ($row['kind'] === 'done') {
                $complete++;
            }
            foreach ($list as $task) {
                if ($task['mode'] === 'action') {
                    $groups[$task['key']][] = $task;

                    continue;
                }
                $put($task);
            }
        }
        unset($row);
        foreach ($groups as $action => $items) {
            $task = $items[0];
            $ids = array_column($items, 'child');
            if ($action === 'send') {
                $file = collect($board['exports'])->first(fn ($f) => ! $f['is_submitted'] && $f['child_ids'] && ! array_diff($f['child_ids'], $ids));
                if (! $file) {
                    $put($new('bundle', 'submission', 34, '送信するZIPの対象を照合', '一括作成したZIPは対象全員の状態を確認してから記録します。', '提出用ZIPを確認', 'exports', ['critical' => true]));

                    continue;
                }
                $task['export_id'] = $file['id'];
                $task['download'] = route('billing.board.download', $file['id']);
                $ids = $file['child_ids'];
            }
            if ($action === 'prepare') {
                // 止めている児童は除き、残りの児童で確定できる。未確認の件数は確認画面で示す。
                $ids = array_values(array_filter($ids, fn ($id) => ! ($checks[$id]['blocked'] ?? false)));
                if (! $ids) {
                    continue;
                }
                $task['unverified'] = BillingAcknowledgement::summary(array_column(array_intersect_key($checks, array_flip($ids)), 'assessment'))['acknowledged'] ?? 0;
            }
            if (count($ids) > 1) {
                unset($task['child'],$task['name']);
            }
            $task['ids'] = $ids;
            $put($task);
        }
        if (! $focus) {
            foreach ($board['late'] as $late) {
                $put($new('late:'.$late['month'].':'.$late['child_id'], 'actual', 66, '月遅れの原月を確認', '保留理由と再開条件を照合します。', '元の月を開く', 'link', [
                    'month' => $late['month'], 'name' => $late['name'], 'href' => route('billing.workflow.index', ['month' => $late['month'], 'child_id' => $late['child_id']])]));
            }
            foreach ([$board['returns'], $board['corrections']] as $i => $cases) {
                foreach ($cases as $case) {
                    $original = $i ? $case->original_year_month : $case->year_month;
                    if ($original === $month && collect($board['rows'])->contains('child_id', $case->child_id)) {
                        continue;
                    }
                    $wait = $i ? ($case->status === 'submitted' && ! $case->needsSubmissionCheck()) : $case->status === 'resubmitted';
                    $key = ($i ? 'claim' : 'return').'-'.$case->id;
                    $label = $i ? '過誤申立　'.$case->displayStatus() : '返戻　'.$case->received_at?->format('Y-m-d');
                    $reason = $i ? $case->reason : $case->return_reason;
                    $put($new($key, 'acceptance', 85, $label.'　'.Str::limit((string) $reason, 48),
                        '原月と通知の期限を照合してください。', '原月の案件を確認', 'link', [
                            'month' => $original, 'name' => $case->child?->name, 'critical' => ! $wait,
                            'href' => route($i ? 'billing.error-claims.index' : 'billing.returns.index', ['month' => $original, 'child_id' => $case->child_id, 'case_id' => $case->id]).'#'.$key,
                        ] + ($wait ? ['wait' => 'external'] : [])));
                }
            }
        }
        usort($pending, self::compare(...));
        usort($alerts, self::compare(...));
        $current = array_shift($pending);
        // A critical exception stays visible on its own tab. It cannot silently skip an unfinished stage.
        $first = null;
        foreach ($board['flow'] as &$step) {
            $ids = $focus ? array_intersect($step['scope_ids'], [$focus]) : $step['scope_ids'];
            $step['other_months'] = count(array_filter($alerts, fn ($a) => $a['stage'] === $step['key'] && $a['month'] !== $month));
            $step['alerts'] = count(array_filter($alerts, fn ($a) => $a['stage'] === $step['key'] && $a['month'] === $month
                && (!empty($a['critical']) || ($a['urgent'] && str_starts_with($a['key'], 'cap:')))));
            if ($step['alerts'] && !in_array($step['status'], ['complete', 'none'], true)) {
                $step['status'] = 'problem';
            }
            if ($step['key']==='cap') {
                $households = collect($board['households'] ?? [])->whereNotNull('group');
                $step['alerts'] = max(0, $step['alerts'] - count(array_filter($alerts, fn ($a) =>
                    $a['stage']==='cap' && $a['month']===$month && ($a['code']??null)==='nhif_household_pending')))
                    + $households->pluck('group')->unique()->count();
            }
            if (!$first && array_diff($ids, $step['completed_ids'])) {
                $first = $step['key'];
            }
            $step['current'] = $first === $step['key'];
        }
        if (!$first) {
            $first = $current['stage'] ?? ($complete ? 'proxy' : 'actual');
            foreach ($board['flow'] as &$step) {
                $step['current'] = $step['key'] === $first;
            }
        }
        unset($step);
        if ($board['last_action']) {
            $next = collect([$current, ...$pending, ...$waiting])->firstWhere('stage', $first);
            $board['last_action']['next'] = $next['title'] ?? null;
        }
        $board['agenda'] = compact('current', 'pending', 'waiting', 'alerts', 'complete');

        return $board;
    }

    private const LABELS = ['close' => 'ui_0e066a6038', 'calculate' => 'ui_36621d7431', 'prepare' => 'ui_e540762a27', 'send' => 'ui_2980656b4d', 'invoice' => 'ui_3b52a58d91', 'deliver' => 'ui_bf338987d4', 'proxy' => 'ui_3338004dc9'];

    private static function compare(array $a, array $b): int
    {
        return [$a['rank'], $a['due'] ?? '9999', $a['child'] ?? 0, $a['key']] <=> [$b['rank'], $b['due'] ?? '9999', $b['child'] ?? 0, $b['key']];
    }

    private static function order(array $work): int
    {
        return match (explode(':', $work['key'])[0]) {
            'record','missing' => 5, 'changed' => 9, 'return','claim','overpayment','correction' => 11,
            'receipt' => 23, 'cap' => 31, 'guardian' => ! empty($work['blocking']) ? 6 : 72,
            'opening' => 99, default => 70,
        };
    }

    private function preflight(array $board, int $facility): array
    {
        $ids = collect($board['rows'])->whereIn('action', ['prepare','detail'])->where('finalized', false)->pluck('child_id')->all();
        if (! $ids) {
            return [];
        }
        $month = $board['month'];
        $history = BillingPreflightRecord::where(['facility_id' => $facility, 'year_month' => $month, 'kind' => 'review'])
            ->whereIn('child_id', $ids)->orderBy('id')->pluck('basis_hash', 'child_id');
        $result = [];
        $copy = $board['guide']['ui']['preflight']['areas'];
        foreach (app(BillingPreflight::class)->assess(Facility::findOrFail($facility), $month, $ids) as $check) {
            if ($check['past'] || (! $check['days'] && ! $check['checks'])) {
                continue;
            }
            $level = BillingPreflight::level($check['checks']);
            $first = collect($check['checks'])->firstWhere('level',$level);
            $result[$check['id']] = [
                'recorded' => hash_equals($check['basis'],$history->get($check['id'],'')),
                'blocked' => $level === 'blocked',
                'first' => $level === 'blocked' ? BillingPreflightPresentation::findingFor($first, $check, $month) : null,
                // 提出を止めない確認（要確認・判定不能）の数。事業所・月・連携の共通項目は児童ごとに数えない
                'unverified' => count(array_filter($check['checks'], fn ($c) => in_array($c['level'], ['review', 'unknown'], true)
                    && ! in_array(BillingFocus::scope($c, $check['reductionKeys'] ?? []), ['system', 'facility', 'month'], true))),
                'areas' => collect($check['checks'])->groupBy('area')->map(fn ($c) => BillingPreflight::level($c->all()))->all(),
                'level' => $level, 'assessment' => $check,
                'why' => ($first ? ($first['date'] ?? $month).'　'.$copy[$first['area']].'などを確認。' : '自動検査で指摘はありません。').'原簿と照合して確認結果を記録します。確定は別の操作です。',
            ];
        }

        return $result;
    }
}
