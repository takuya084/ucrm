<?php

namespace App\Http\Controllers\Billing;

use App\Exceptions\BaseCodeResolutionException;
use App\Http\Controllers\Controller;
use App\Models\{Facility, StaffQualification, UsageRecord};
use App\Services\Billing\{BillingClaimScope, BillingMonth, ExtensionStaffingReview, ExtensionSupportReview, IssueCatalog};
use App\Services\TransportEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class ExtensionSupportController extends Controller
{
    public function index(Request $request, ExtensionSupportReview $review, ExtensionStaffingReview $staffing)
    {
        $facility = Facility::findOrFail($this->facilityId());
        $month = BillingMonth::resolve($request, true);
        $focus = $request->integer('child_id') ?: null;
        $selected = $request->integer('usage_id') ?: null;
        $all = $review->forMonth($facility, $month);
        $rows = $focus ? $all->where('child_id', $focus) : $all;
        $row = $selected ? $rows->firstWhere('usage_id', $selected) : null;
        $form = null;
        if ($row && $row['requested'] && $row['billing_target'] && $row['service_type'] && Schema::hasTable('billing_extension_staffing')) {
            $record = UsageRecord::where('facility_id', $facility->id)->find($selected);
            if ($record && $record->status === 'attended') {
                try {
                    $form = $staffing->form($record, $row['service_type']);
                    $form['editable'] = $request->user()->staff->isAdmin()
                        && !BillingClaimScope::locked($facility->id, $month, $record->child_id)
                        && !TransportEvidence::paid($facility->id, $record->child_id, $month);
                } catch (BaseCodeResolutionException | ValidationException) {
                    // The day-level issue already directs the user to the plan or attendance record.
                }
            }
        }

        return Inertia::render('Billing/ExtensionSupport', [
            'month'=>$month, 'focus'=>$request->boolean('overview') ? null : $focus, 'selected'=>$selected, 'staffing'=>$form,
            'children'=>$all->unique('child_id')->map(fn ($x) => ['id'=>$x['child_id'],'name'=>$x['name']])->values(),
            'rows'=>($request->boolean('overview') ? $all : $rows)->map(fn ($x) => array_replace($x, ['issues'=>array_map(
                fn ($code) => IssueCatalog::message($code, ['date'=>$x['date'] ?? $month]), $x['issues'])]))->values(),
            'qualifications'=>array_map(fn ($item) => $item['name'], StaffQualification::TYPES),
        ]);
    }

    public function staffing(Request $request, UsageRecord $usageRecord, ExtensionStaffingReview $review)
    {
        $input = $request->validate([
            'basis'=>['required','string','size:64','regex:/^[a-f0-9]+$/D'], 'revision'=>['required','integer','min:0'],
            'source'=>['required','string','max:1000'], 'sides'=>['required','array:before,after'],
            'sides.*'=>['required','array:start,end,segments'],
            'sides.*.start'=>['required','date_format:H:i'], 'sides.*.end'=>['required','date_format:H:i','after:sides.*.start'],
            'sides.*.segments'=>['present','array','max:80'], 'sides.*.segments.*'=>['required','array:staff_id,from,to,required,nurse'],
            'sides.*.segments.*.staff_id'=>['required','integer','min:1'], 'sides.*.segments.*.from'=>['required','date_format:H:i'],
            'sides.*.segments.*.to'=>['required','date_format:H:i','after:sides.*.segments.*.from'],
            'sides.*.segments.*.required'=>['sometimes','boolean'], 'sides.*.segments.*.nurse'=>['sometimes','boolean'],
        ]);
        $record = $review->record($this->facilityId(), $usageRecord->id, $input, (int) $request->user()->id);

        return to_route('billing.extension-support.index', ['month'=>$record->date->format('Y-m'), 'child_id'=>$record->child_id, 'usage_id'=>$record->id, 'overview'=>1])
            ->with(['message'=>'延長支援の実配置記録を保存しました。', 'status'=>'success']);
    }
}
