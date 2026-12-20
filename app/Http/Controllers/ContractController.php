<?php

namespace App\Http\Controllers;

use App\Models\Child;
use App\Models\Contract;
use App\Models\RecipientCertificate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 受給者証の事業者記入欄（契約支給量・契約日・終了日・欄番号）。明細書の契約情報レコードの根拠。
 * 確定済みの請求は確定時の根拠を保存しているため、ここでの修正は確定済みの請求データを変えない。
 */
class ContractController extends Controller
{
    public function store(Request $request, Child $child, RecipientCertificate $certificate)
    {
        $this->authorizeCertificate($child, $certificate);
        $data = $this->validated($request, $certificate);

        DB::transaction(function () use ($child, $certificate, $data) {
            Child::whereKey($child->id)->lockForUpdate()->firstOrFail();
            Contract::create($data + ['child_id' => $child->id, 'facility_id' => $child->facility_id, 'recipient_certificate_id' => $certificate->id]);
        });

        return back()->with(['message' => '契約内容を登録しました。', 'status' => 'success']);
    }

    public function update(Request $request, Child $child, RecipientCertificate $certificate, Contract $contract)
    {
        $this->authorizeCertificate($child, $certificate);
        abort_if($contract->child_id !== $child->id || $contract->facility_id !== $child->facility_id, 404);
        abort_if($contract->recipient_certificate_id !== null && $contract->recipient_certificate_id !== $certificate->id, 404);
        $data = $this->validated($request, $certificate);

        DB::transaction(function () use ($child, $contract, $data) {
            Child::whereKey($child->id)->lockForUpdate()->firstOrFail();
            Contract::whereKey($contract->id)->lockForUpdate()->firstOrFail()->update($data);
        });

        return back()->with(['message' => '契約内容を更新しました。', 'status' => 'success']);
    }

    private function authorizeCertificate(Child $child, RecipientCertificate $certificate): void
    {
        abort_if($child->facility_id !== $this->facilityId(), 403);
        abort_if($certificate->child_id !== $child->id, 404);
    }

    private function validated(Request $request, RecipientCertificate $certificate): array
    {
        $data = $request->validate([
            'contracted_amount' => ['required', 'integer', 'min:1', 'max:31'],
            'contract_start_date' => ['required', 'date'],
            'contract_end_date' => ['nullable', 'date', 'after_or_equal:contract_start_date'],
            'record_number' => ['required', 'integer', 'min:1', 'max:99'],
            'first_service_date' => ['nullable', 'date'],
        ], [], [
            'contracted_amount' => '契約支給量', 'contract_start_date' => '契約日', 'contract_end_date' => '契約終了日',
            'record_number' => '事業者記入欄番号', 'first_service_date' => '最初の提供日',
        ]);
        // 契約支給量は支給決定の量を超えられない（事業所編 契約情報レコードのデータ設定方法）
        if ($certificate->monthly_limit && (int) $data['contracted_amount'] > (int) $certificate->monthly_limit) {
            throw ValidationException::withMessages(['contracted_amount' => '契約支給量が受給者証の支給量（'.(int) $certificate->monthly_limit.'日）を超えています。']);
        }
        $data['record_number'] = (string) $data['record_number'];

        return $data;
    }
}
