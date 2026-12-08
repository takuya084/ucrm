<?php

namespace App\Services\Billing;

/** Compares the booked use window and attendance without deriving billable support time. */
final class ReservationAttendanceDifference
{
    public function assess(string $reservationStatus, ?array $reservation, ?array $actual): array
    {
        $scheduled = $reservationStatus === 'reserved';
        $attended = ($actual['status'] ?? null) === 'attended';
        $absent = in_array($actual['status'] ?? null, ['absent', 'absent_notice', 'cancel'], true);
        $arrival = self::minute($actual['check_in_time'] ?? null);
        $departure = self::minute($actual['check_out_time'] ?? null);
        $start = self::minute($reservation['start'] ?? null);
        $end = self::minute($reservation['end'] ?? null);
        $actualValid = $attended && $arrival !== null && $departure !== null && $departure > $arrival;
        $reservationValid = $scheduled && $start !== null && $end !== null && $end > $start;
        $startOffset = $reservationValid && $actualValid ? $arrival - $start : null;
        $endOffset = $reservationValid && $actualValid ? $departure - $end : null;
        $status = match (true) {
            !$scheduled && $reservationStatus !== 'no_booking' => $reservationStatus,
            $scheduled && $absent => 'booked_absent',
            $scheduled && (!$attended || ($arrival === null && $departure === null)) => 'missing_actual',
            $attended && !$actualValid => 'actual_time_unconfirmed',
            !$scheduled && $actualValid => 'missing_booking',
            $scheduled && !$reservationValid => 'booking_time_unconfirmed',
            $actualValid && $reservationValid && ($startOffset !== 0 || $endOffset !== 0) => 'time_difference',
            $actualValid && $reservationValid => 'matches',
            default => 'no_usage',
        };
        $billingReview = (bool) ($actual['billing_target'] ?? true) && match ($status) {
            'missing_actual', 'actual_time_unconfirmed', 'missing_booking' => true,
            'time_difference' => $startOffset !== $endOffset || (bool) ($actual['billing_context']['extension_requested'] ?? false),
            default => false,
        };

        return [
            'status' => $status, 'billing_review' => $billingReview,
            'start_offset' => $startOffset, 'end_offset' => $endOffset,
            'booked_start' => $this->display($reservation['start'] ?? null), 'booked_end' => $this->display($reservation['end'] ?? null),
            'actual_start' => $attended ? $this->display($actual['check_in_time'] ?? null) : null,
            'actual_end' => $attended ? $this->display($actual['check_out_time'] ?? null) : null,
            'actual_status' => $actual['status'] ?? null,
        ];
    }

    public static function minute(mixed $time): ?int
    {
        return is_string($time) ? BillingTimeAssessment::minute($time) : null;
    }

    private function display(mixed $time): ?string
    {
        return self::minute($time) !== null ? substr($time, 0, 5) : null;
    }
}
