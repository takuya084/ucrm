<?php

namespace App\Services;

use App\Models\GuardianInvoice;
use App\Models\ServiceCodeMaster;
use App\Models\UsageRecord;
use App\Services\Billing\BillingBoardPresentation;
use Illuminate\Validation\ValidationException;

final class TransportEvidence
{
    public const DIRECTIONS = ['pickup', 'dropoff'];

    public static function performed(UsageRecord $record, string $direction): bool
    {
        return $record->status === 'attended'
            && !$record->trashed()
            && ($record->transport_evidence['manual'][$direction] ?? null) !== 'none'
            && ($record->transport_evidence['remote'][$direction]['plan'] ?? null) !== 'guardian'
            && (bool) $record->{$direction.'_done'};
    }

    public static function additionDirection(?ServiceCodeMaster $code): ?string
    {
        if ($code?->category === 'addition') {
            foreach (self::DIRECTIONS as $direction) {
                if (!empty($code->conditions['requires_'.$direction])) {
                    return $direction;
                }
            }
        }
        return null;
    }

    public static function choices(UsageRecord $record): array
    {
        $choices = [];
        foreach (self::DIRECTIONS as $direction) {
            $choices[$direction] = $record->transport_evidence['manual'][$direction]
                ?? (!isset($record->transport_evidence['remote']) && $record->{$direction.'_done'} ? 'performed' : 'auto');
        }
        return $choices;
    }

    public static function paid(int $facility, int $child, string $month): bool
    {
        return GuardianInvoice::where('facility_id', $facility)->where('child_id', $child)->where('year_month', $month)
            ->get()->contains(fn (GuardianInvoice $invoice) => BillingBoardPresentation::hasPayment($invoice));
    }

    public static function assertEditableWhenChanged(?UsageRecord $record, array $values): void
    {
        if ($record && (isset($values['transport_evidence']) || (bool) $record->pickup_done !== $values['pickup_done']
            || (bool) $record->dropoff_done !== $values['dropoff_done'])
            && self::paid($record->facility_id, $record->child_id, $record->date->format('Y-m'))) {
            throw ValidationException::withMessages(['transport_review' => '入金記録があるため送迎実績を変更できません。請求ボードの訂正を確認してください。']);
        }
    }

    public static function imported(UsageRecord $record, array $remote): array
    {
        $evidence = $record->transport_evidence ?? [];
        $values = [];
        foreach (self::DIRECTIONS as $direction) {
            $values[$direction.'_done'] = $remote[$direction]['plan'] !== 'guardian' && match ($evidence['manual'][$direction] ?? null) {
                'performed' => true,
                'none' => false,
                default => $remote[$direction]['at'] !== null,
            };
        }

        $evidence['remote'] = $remote;
        if ($evidence !== $record->transport_evidence) {
            $values['transport_evidence'] = $evidence;
        }

        return $values;
    }

    public static function edited(?UsageRecord $record, array $input): array
    {
        $previous = $record?->transport_evidence ?? [];
        $evidence = $previous;
        $values = [];
        foreach (self::DIRECTIONS as $direction) {
            $field = $direction.'_done';
            $choice = $input['transport_review'][$direction] ?? null;
            $current = (bool) $record?->{$field};
            $flag = (bool) ($input[$field] ?? $current);
            if ($choice === null && $current !== $flag) {
                $choice = $flag ? 'performed' : 'none';
            }
            if ($choice === 'auto') {
                unset($evidence['manual'][$direction]);
                $remote = $evidence['remote'][$direction] ?? [];
                $flag = ($remote['plan'] ?? null) !== 'guardian' && isset($remote['at']);
            } elseif ($choice !== null) {
                $evidence['manual'][$direction] = $choice;
                $flag = $choice === 'performed';
            }
            $values[$field] = $flag && ($evidence['remote'][$direction]['plan'] ?? null) !== 'guardian';
        }
        if ($evidence !== $previous) {
            $values['transport_evidence'] = $evidence;
        }

        return $values;
    }
}
