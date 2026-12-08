<?php

namespace App\Services\Billing;

use App\Exceptions\BaseCodeResolutionException;
use App\Models\{AuditLog, BillingExtensionStaffing, Facility, ShiftEntry, Staff, UsageRecord};
use App\Services\{ChildServiceType, SchoolDayCalendar, TransportEvidence};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

final class ExtensionStaffingReview
{
    private const REQUIRED_ROLES = ['hoikushi', 'jidou_shidouin', 'jidou_hattatsu_kanri'];

    public function __construct(private BillingTimeAssessment $time, private BillingRules $rules) {}

    public function forRecord(UsageRecord $record, string $type, ?Collection $history = null): array
    {
        $date = $record->date->toDateString();
        $school = $type === 'houday' && SchoolDayCalendar::value($record->facility_id, $record->child_id, $date) === true;
        $schedule = $this->time->schedule($this->time->plan($record), $school);
        $assessment = $this->time->assess($record, $type);
        $basis = hash('sha256', serialize([$type, $school, $assessment['evidence_hash']]));
        $history ??= Schema::hasTable('billing_extension_staffing') ? $this->entries($record)->limit(1)->get() : collect();
        $latest = $history->first();
        $evidence = $latest?->evidence ?? [];
        $staff = $this->staff($record);
        $current = $latest !== null && hash_equals($basis, $latest->basis_hash)
            && collect($evidence['sides'])->flatMap(fn ($side) => $side['segments'])->every(
                fn ($row) => $row['qualifications'] === $this->qualifications($staff->get($row['staff_id']))
            );
        $checks = $current ? $this->checks($record, $schedule, $assessment['band'], $evidence['sides'], $staff) : [];
        return [
            'basis' => $basis, 'revision' => $latest?->id ?? 0, 'current' => $current,
            'checks' => $checks, 'passes' => $current && $checks !== [] && collect($checks)->every(fn ($check) => $check['passes']),
            'source' => $evidence['source'] ?? '', 'sides' => $evidence['sides'] ?? [],
        ];
    }

    public function assertRecord(UsageRecord $record, string $type): void
    {
        if (TransportEvidence::paid($record->facility_id, $record->child_id, $record->date->format('Y-m'))) return;
        $review = $this->forRecord($record, $type);
        if (!$review['passes']) {
            IssueCatalog::raise($review['current'] ? 'extension_staffing_actual_unmet' : 'extension_staffing_actual_missing', ['date' => $record->date->toDateString()]);
        }
    }

    public function form(UsageRecord $record, string $type): array
    {
        $history = $this->entries($record)->with('actor:id,name')->get();
        $staff = $this->staff($record);
        $shift = $this->shifts($record, $staff);
        $scope = $this->forRecord($record, $type, $history);
        return $scope + [
            'staff' => $staff->map(fn (Staff $person) => ['id'=>$person->id, 'name'=>$person->name,
                'qualifications'=>$person->qualifications->pluck('qualification'),
                'shift'=>$shift->get($person->id, collect()),
            ])->values(),
            'history' => $history->map(fn ($entry) => ['id'=>$entry->id, 'at'=>$entry->created_at->timezone('Asia/Tokyo')->format('Y/m/d H:i'),
                'actor'=>$entry->actor?->name, 'source'=>$entry->evidence['source'], 'sides'=>$entry->evidence['sides']])->all(),
        ];
    }

    public function record(int $facility, int $recordId, array $input, int $actor): UsageRecord
    {
        return DB::transaction(function () use ($facility, $recordId, $input, $actor) {
            Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
            $record = UsageRecord::where('facility_id', $facility)->whereHas('child', fn ($q) => $q->where('facility_id', $facility))
                ->lockForUpdate()->findOrFail($recordId);
            $date = $record->date->toDateString();
            $month = $record->date->format('Y-m');
            abort_if(BillingClaimScope::locked($facility, $month, $record->child_id) || TransportEvidence::paid($facility, $record->child_id, $month), 423);
            $type = ChildServiceType::forDate($facility, $record->child_id, $date)['type'];
            if (!$type || $record->status !== 'attended' || !$record->billing_target || !($record->billing_context['extension_requested'] ?? false)) {
                throw ValidationException::withMessages(['source'=>'日別実績で延長支援の実施・算定条件を先に記録してください。']);
            }
            try { $scope = $this->forRecord($record, $type); }
            catch (BaseCodeResolutionException $e) { throw ValidationException::withMessages(['source'=>$e->getMessage()]); }
            if ($scope['revision'] !== (int) $input['revision'] || !hash_equals($scope['basis'], $input['basis'])) {
                throw ValidationException::withMessages(['source'=>'計画・実績または配置記録が更新されました。最新の内容を確認してください。']);
            }
            $staff = $this->staff($record);
            $shift = $this->shifts($record, $staff);
            $sides = [];
            foreach ($input['sides'] as $side => $window) {
                if (!(int) ($record->billing_context[$side.'_minutes'] ?? 0)) continue;
                foreach ($window['segments'] as &$segment) {
                    $person = $staff->get((int) $segment['staff_id']);
                    abort_unless($person, 404);
                    $segment['staff_id'] = $person->id;
                    $segment['name'] = $person->name;
                    $segment['qualifications'] = $this->qualifications($person);
                    $segment['shift'] = $shift->get($person->id, collect())->all();
                    $segment['required'] = (bool) ($segment['required'] ?? false);
                    $segment['nurse'] = (bool) ($segment['nurse'] ?? false);
                }
                unset($segment);
                $sides[$side] = $window;
            }
            $entry = BillingExtensionStaffing::create(['facility_id'=>$facility,'usage_record_id'=>$record->id,'actor_id'=>$actor,
                'basis_hash'=>$scope['basis'],'evidence'=>['source'=>$input['source'],'sides'=>$sides]]);
            AuditLog::record('billing.extension_staffing_recorded', $entry, null, ['child_id'=>$record->child_id,'service_date'=>$date]);
            return $record;
        }, 3);
    }

    private function checks(UsageRecord $record, array $schedule, string $band, array $sides, Collection $staff): array
    {
        $rules = $this->rules->forDate($record->facility_id, $record->date->toDateString())->rules;
        $context = $record->billing_context;
        $checks = [];
        foreach (['before','after'] as $side) {
            $duration = (int) ($context[$side.'_minutes'] ?? 0);
            if ($duration === 0) continue;
            $children = (int) ($context[$side.'_children'] ?? 0);
            $required = BillingTimeAssessment::requiredStaff($rules, $children);
            $support = $sides[$side] ?? [];
            $start = BillingTimeAssessment::minute($support['start'] ?? null);
            $end = BillingTimeAssessment::minute($support['end'] ?? null);
            $base = BillingTimeAssessment::minute($schedule[$side === 'before' ? 'planned_start_time' : 'planned_end_time']);
            $arrival = BillingTimeAssessment::minute($record->check_in_time);
            $departure = BillingTimeAssessment::minute($record->check_out_time);
            if ($start === null || $end === null || $end - $start !== $duration || $base === null || $arrival === null || $departure === null
                || $start < $arrival || $end > $departure || ($side === 'before' ? $end > $base : $start < $base)) {
                $checks[$side] = ['passes'=>false,'window_invalid'=>true,'required'=>$required,'gaps'=>[]];
                continue;
            }
            $segments = $this->segments($support['segments'], $staff, $start, $end);
            $edges = $segments->flatMap(fn ($segment) => [$segment['from'], $segment['to']])->push($start, $end)->unique()->sort()->values()->all();
            $gaps = [];
            for ($i = 1; $i < count($edges); $i++) {
                $from = $edges[$i-1]; $to = $edges[$i];
                $cover = $segments->filter(fn ($segment) => $segment['from'] <= $from && $segment['to'] >= $to)->groupBy('id');
                $count = $cover->count();
                $qualified = $cover->filter(fn ($person) => $person->contains('qualified', true))->count();
                $nurses = $cover->filter(fn ($person) => $person->contains('nurse', true))->count();
                if ($count < $required || $qualified < $rules['qualified_staff_minimum'] || ($band === 'medical' && $nurses < 1)) {
                    $gaps[] = compact('from','to','count','qualified','nurses');
                }
            }
            $checks[$side] = ['passes'=>!$gaps,'window_invalid'=>false,'required'=>$required,'gaps'=>$gaps];
        }
        return $checks;
    }

    private function segments(array $entries, Collection $staff, int $start, int $end): Collection
    {
        return collect($entries)->map(function ($row) use ($staff, $start, $end) {
            $person = $staff->get($row['staff_id']);
            $from = BillingTimeAssessment::minute($row['from']);
            $to = BillingTimeAssessment::minute($row['to']);
            if (!$person || $from === null || $to === null || $to <= $from || $to <= $start || $from >= $end) return null;
            $codes = $person->qualifications->pluck('qualification');
            return ['id'=>$person->id,'from'=>max($start,$from),'to'=>min($end,$to),
                'qualified'=>$row['required'] && $codes->intersect(self::REQUIRED_ROLES)->isNotEmpty(),
                'nurse'=>$row['nurse'] && $codes->contains('kango')];
        })->filter();
    }

    private function entries(UsageRecord $record): \Illuminate\Database\Eloquent\Builder
    {
        return BillingExtensionStaffing::where('facility_id', $record->facility_id)->where('usage_record_id', $record->id)->latest('id');
    }

    private function qualifications(?Staff $staff): ?array
    {
        return $staff?->qualifications->pluck('qualification')->unique()->sort()->values()->all();
    }

    private function shifts(UsageRecord $record, Collection $staff): Collection
    {
        return ShiftEntry::whereHas('monthlyShift', fn ($query) => $query->where('facility_id', $record->facility_id))
            ->whereIn('staff_id', $staff->keys())->where('date', $record->date->toDateString())->get()->groupBy('staff_id')
            ->map(fn ($entries) => $entries->map(fn ($entry) => ['start'=>$entry->start_time, 'work_type'=>$entry->work_type])->values());
    }

    private function staff(UsageRecord $record): Collection
    {
        return Staff::where('facility_id', $record->facility_id)->with('qualifications:id,staff_id,qualification')->get(['id','name','joined_at'])
            ->filter(fn (Staff $person) => !$person->joined_at || $person->joined_at->toDateString() <= $record->date->toDateString())->keyBy('id');
    }
}
