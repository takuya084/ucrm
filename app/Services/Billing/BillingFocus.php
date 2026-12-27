<?php

namespace App\Services\Billing;

use App\Models\BillingDetail;
use App\Services\Billing\Nhif\HouseholdReview;

/** Read-only grouping. No grouped item, display status or link is an authorisation to submit. */
final class BillingFocus
{
    public static function board(array $board, int $facility): array
    {
        $month = $board['month'];
        $states = app(HouseholdReview::class)->states($facility, $month, array_column($board['rows'], 'child_id'));
        $certificates = BillingDetail::whereIn('id', array_filter(array_column($board['rows'], 'detail_id')))
            ->whereHas('billingPeriod', fn ($q) => $q->where('facility_id', $facility)->where('year_month', $month))
            ->pluck('recipient_certificate_id', 'child_id');
        $board['households'] = [];
        $groups = [];
        foreach ($board['rows'] as &$row) {
            $id = $row['child_id'];
            $state = $states[$id];
            // Equal relationship sets identify candidates only. Never merge unrelated children with no links.
            $pending = !$row['finalized'] && in_array($state['status'], ['unknown', 'managed'], true);
            $group = !$pending ? null : ($state['linked'] ? ($groups[$state['signature']] ??= $id) : $id);
            unset($state['signature'], $state['linked']);
            $board['households'][] = $state + ['name' => $row['display_name'], 'group' => $group];
            $row['household_pending'] = $pending;
            // A recorded decision is distinct from a completed household allocation.
            $row['household_status'] = $state['status'];
            if ($pending && $row['flow_stage'] === 'submission') {
                $row['flow_stage'] = 'cap';
            }
            foreach ($row['diagnostics'] as &$issue) {
                $code = $issue['code'] ?? '';
                if (in_array($code, ['nhif_decision_code_missing', 'nhif_decision_code_mismatch'], true)
                    && $certificates->get($id) && !$row['finalized']) {
                    $issue['direct'] = route('children.certificates.edit', [
                        'child'=>$id, 'certificate'=>$certificates[$id], 'billing_month'=>$month, 'inspection'=>1,
                    ]).'#certificate-decision_service_code';
                }
            }
            unset($issue);
        }
        unset($row);
        $board['flow'] = BillingFlow::stages($board['rows'], null);
        return $board;
    }

    public static function scope(array $check, array $keys = []): string
    {
        $area = $check['area'];
        if ($area === 'reservation') {
            if (in_array($check['code'], ['not_checked','unavailable'], true)) return 'system';
            if ($check['code'] === 'unlinked') return 'child';
        }
        if ($area === 'reduction' && $check['code'] === 'reduction_review_required') {
            $key = $keys[$check['reason']] ?? null;
            if (!$key || $key === 'plan') return 'child';
            return $key === 'scope' || str_starts_with($key, 'rolling') ? 'month' : 'facility';
        }
        if ($area === 'interoffice') return 'partner';
        return $check['date'] ? 'day' : 'child';
    }

    public static function common(array $rows, string $month): array
    {
        $groups = [];
        foreach ($rows as $row) {
            if ($row['past']) continue;
            foreach ($row['checks'] as $check) {
                $scope = self::scope($check, $row['reductionKeys'] ?? []);
                if (!in_array($scope, ['facility','month','system'], true)) continue;
                $system = $scope === 'system';
                $type = $system ? null : $row['service_type'];
                $key = $system ? 'reservation' : 'reduction:'.$type;
                $group = &$groups[$key];
                $group ??= [
                    'key'=>$key, 'system'=>$system, 'service'=>$type,
                    'href'=>$system ? route('billing.reservation-review.index', ['month'=>$month])
                        : route('billing.reductions.index', ['month'=>$month, 'service_type'=>$type]).'#reduction-scope',
                    'items'=>[], 'ids'=>[], 'blocks'=>false,
                ];
                $group['blocks'] = $group['blocks'] || $check['level'] === 'blocked';
                $group['ids'][$row['id']] = true;
                $group['items'][$check['reason'] ?: $check['code']] = $scope;
                unset($group);
            }
        }
        foreach ($groups as &$group) {
            $group['count'] = count($group['ids']);
            unset($group['ids']);
        }
        return array_values($groups);
    }
}
