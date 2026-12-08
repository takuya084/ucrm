<?php

namespace App\Services\Billing;

use App\Models\BillingPeriod;
use App\Models\BillingWorkflowEvent;
use App\Models\Child;
use App\Models\Facility;
use App\Models\GuardianInvoice;
use App\Models\UsageRecord;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class PerformanceGuardianConfirmation
{
    public const EVENT_PREFIX = 'guardian-actual:';
    public const LABELS = [
        'unconfirmed' => '未確認',
        'confirmed' => '確認済み',
        'disputed' => '内容相違あり',
        'recheck_pending' => '再確認待ち',
    ];

    public function __construct(private BillingWorkflow $workflow) {}

    public function forMonth(int $facility, string $month, ?int $child = null, bool $history = false): Collection
    {
        $events = $this->events($facility, $month, $child)->groupBy('event_key');
        $records = UsageRecord::where('facility_id', $facility)->where('date', 'like', $month.'%')
            ->when($child !== null, fn ($query) => $query->where('child_id', $child))
            ->get()->keyBy(fn (UsageRecord $record) => $this->key($record->child_id, $record->date->toDateString()));
        $schoolDays = DB::table('child_school_days')->where('facility_id', $facility)->where('date', 'like', $month.'%')
            ->when($child !== null, fn ($query) => $query->where('child_id', $child))
            ->get(['child_id', 'date', 'is_school_day'])
            ->keyBy(fn ($day) => $this->key($day->child_id, substr($day->date, 0, 10)));
        $keys = $records->filter(fn (UsageRecord $record) => $record->status === 'attended')->keys()
            ->merge($events->keys())->unique();
        $actors = $history ? User::whereIn('id', $events->flatten(1)->pluck('actor_id')->filter()->unique())
            ->get(['id', 'name'])->keyBy('id') : collect();

        return $keys->map(function (string $key) use ($events, $records, $schoolDays, $history, $actors) {
            [, $child, $date] = explode(':', $key);
            $entries = $events->get($key, collect());
            $row = $this->project((int) $child, $date, $records->get($key), $schoolDays->get($key)?->is_school_day, $entries->last());
            if ($history) {
                $row['history'] = $entries->reverse()->values()->map(fn (BillingWorkflowEvent $event) => [
                    'id' => $event->id,
                    'status' => self::LABELS[$event->payload['status']],
                    'at' => $event->payload['at'],
                    'method' => $event->payload['method'] ?? null,
                    'guardian' => $event->payload['guardian'] ?? null,
                    'note' => $event->payload['note'] ?? null,
                    'recorded_by' => $actors->get($event->actor_id)?->name,
                    'recorded_at' => $event->created_at->copy()->timezone('Asia/Tokyo')->format('Y/m/d H:i'),
                ])->all();
            }
            return $row;
        })->sortBy([['date', 'asc'], ['child_id', 'asc']])->values();
    }

    public function assertClaimsReady(BillingPeriod $period): void
    {
        $events = $this->events($period->facility_id, $period->year_month);
        if ($events->isEmpty()) {
            return;
        }

        $ids = $period->billingDetails()->pluck('child_id');
        $held = BillingClaimScope::cases($period->facility_id, $period->year_month)->where('on_hold', true);
        foreach ($this->forMonth($period->facility_id, $period->year_month) as $row) {
            if ($row['blocks'] && $ids->contains($row['child_id']) && !$held->has($row['child_id'])
                && !BillingClaimScope::locked($period->facility_id, $period->year_month, $row['child_id'])) {
                IssueCatalog::raise('guardian_performance_disputed', ['date' => $row['date']]);
            }
        }
    }

    public function record(int $facility, int $child, string $date, array $input, int $actor): void
    {
        if (!Schema::hasTable('billing_workflow_events')) {
            IssueCatalog::raise('board_upgrade_required');
        }
        $month = substr($date, 0, 7);
        DB::transaction(function () use ($facility, $child, $date, $month, $input, $actor) {
            Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
            Child::where('facility_id', $facility)->findOrFail($child);
            if (BillingClaimScope::locked($facility, $month, $child)
                || GuardianInvoice::where('facility_id', $facility)->where('year_month', $month)->where('child_id', $child)
                    ->get()->contains(fn (GuardianInvoice $invoice) => BillingBoardPresentation::hasPayment($invoice))) {
                $this->fail('確定済み・入金記録のある請求です。内容の相違は既存の訂正手順で確認してください。');
            }

            $row = $this->forMonth($facility, $month, $child)->firstWhere('date', $date);
            abort_if($row === null, 404);
            if (!hash_equals($row['token'], $input['token'])) {
                $this->fail('実績や確認状態が変わりました。画面を更新して、内容を確認し直してください。');
            }
            if (!in_array($input['status'], $row['actions'], true)) {
                $this->fail('記録できる確認状態を確認してください。相違がある場合は先に実績を修正してください。');
            }

            $today = now('Asia/Tokyo');
            $at = $input['status'] === 'recheck_pending'
                ? $today
                : Carbon::createFromFormat('!Y-m-d\TH:i', $input['at'], 'Asia/Tokyo');
            if ($at->toDateString() < $date || $at->greaterThan($today)
                || ($row['reported_at'] !== null && $at->lessThan(Carbon::parse($row['reported_at'])))) {
                $this->fail('確認日時は利用日以降かつ現在以前を入力してください。相違の連絡を受けた場合は、その日時以降を入力してください。');
            }

            BillingWorkflowEvent::create([
                'facility_id' => $facility,
                'year_month' => $month,
                'event_key' => $this->key($child, $date),
                'child_id' => $child,
                'actor_id' => $actor,
                'source_hash' => $row['source_hash'],
                'payload' => [
                    'status' => $input['status'],
                    'at' => $at->toIso8601String(),
                    'method' => $input['method'] ?? null,
                    'guardian' => $input['guardian'] ?? null,
                    'note' => $input['note'] ?? null,
                    'reported_at' => match ($input['status']) {
                        'disputed' => $at->toIso8601String(),
                        'recheck_pending' => $row['reported_at'],
                        default => null,
                    },
                ],
            ]);
        });
    }

    private function events(int $facility, string $month, ?int $child = null): Collection
    {
        if (!Schema::hasTable('billing_workflow_events')) {
            return collect();
        }
        return BillingWorkflowEvent::where('facility_id', $facility)->where('year_month', $month)
            ->where('event_key', 'like', self::EVENT_PREFIX.'%')
            ->when($child !== null, fn ($query) => $query->where('child_id', $child))
            ->orderBy('id')->get();
    }

    private function project(int $child, string $date, ?UsageRecord $record, mixed $schoolDay, ?BillingWorkflowEvent $latest): array
    {
        $fields = $record?->only(['id', 'status', 'check_in_time', 'check_out_time', 'pickup_done', 'dropoff_done', 'billing_target', 'service_type', 'billing_context']);
        $source = $this->workflow->hash([$child, $date, $fields, $schoolDay === null ? null : (bool) $schoolDay]);
        $status = $latest?->payload['status'] ?? 'unconfirmed';
        $changed = $latest && !hash_equals($latest->source_hash, $source);
        if ($status === 'confirmed' && $changed) {
            $status = 'recheck_pending';
        }
        $actions = match ($status) {
            'disputed' => $changed ? ['recheck_pending'] : [],
            'confirmed' => ['disputed'],
            default => ['confirmed', 'disputed'],
        };

        return [
            'child_id' => $child,
            'date' => $date,
            'status' => $status,
            'label' => self::LABELS[$status],
            'blocks' => in_array($status, ['disputed', 'recheck_pending'], true),
            'attended' => $record?->status === 'attended',
            'billing_target' => (bool) $record?->billing_target,
            'actions' => $actions,
            'token' => $this->workflow->hash([$source, $latest?->id]),
            'source_hash' => $source,
            'reported_at' => $latest?->payload['reported_at'] ?? null,
        ];
    }

    private function key(int $child, string $date): string
    {
        return self::EVENT_PREFIX.$child.':'.$date;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['guardian_confirmation' => $message]);
    }
}
