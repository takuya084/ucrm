<?php
namespace App\Services;

use App\Models\RecipientCertificate;
use Illuminate\Support\Collection;
use Carbon\Carbon;

/** Date selection shared by attendance, billing, cap management and workflow. */
final class RecipientCertificateSelection
{
    public static function eligible(RecipientCertificate $certificate): bool
    {
        return $certificate->status === 'active'
            || ($certificate->status === 'expired' && $certificate->valid_to !== null);
    }

    public static function onDate(Collection $certificates, string $date): Collection
    {
        return $certificates->filter(fn ($c) => self::eligible($c)
            && (!$c->valid_from || $c->valid_from->format('Y-m-d') <= $date)
            && (!$c->valid_to || $c->valid_to->format('Y-m-d') >= $date));
    }

    public static function forMonth(Collection $certificates, string $month, ?int $billedCertificateId = null): ?RecipientCertificate
    {
        // The invoice engine's certificate is the historical source for this month.
        if ($billedCertificateId !== null) {
            return $certificates->firstWhere('id', $billedCertificateId);
        }
        $end = Carbon::createFromFormat('!Y-m', $month)->endOfMonth()->format('Y-m-d');
        $candidates = $certificates->filter(fn ($c) => self::eligible($c)
            && (!$c->valid_from || $c->valid_from->format('Y-m-d') <= $end)
            && (!$c->valid_to || $c->valid_to->format('Y-m-d') >= $month.'-01'));
        return $candidates->count() === 1 ? $candidates->first() : null;
    }
}
