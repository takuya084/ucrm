<?php
/**
 * Synthetic fixture: registers what staff enter from the recipient certificate for the K122 contract record
 * (decision service code and the provider entry field). Values are fixture choices, never inferred by the app.
 */
function nhifClaimBasisFixture(\App\Models\Child $child, string $contractStart = '2020-01-01', ?string $firstServiceDate = null): \App\Models\Contract
{
    $decision = ['houday' => '631000', 'jidou' => '611000'];
    $certificates = $child->recipientCertificates()->get();
    foreach ($certificates as $certificate) {
        if ($certificate->decision_service_code === null) {
            $type = $certificate->service_type ?: $child->facility?->service_type ?: 'houday';
            $certificate->update(['decision_service_code' => $decision[$type] ?? '631000']);
        }
    }
    $limits = $certificates->pluck('monthly_limit')->filter()->map(fn ($v) => (int) $v);

    return \App\Models\Contract::create([
        'child_id' => $child->id, 'facility_id' => $child->facility_id,
        'contracted_amount' => $limits->isEmpty() ? 23 : $limits->min(),
        'contract_start_date' => $contractStart, 'first_service_date' => $firstServiceDate ?? $contractStart,
        'record_number' => '1',
    ]);
}
