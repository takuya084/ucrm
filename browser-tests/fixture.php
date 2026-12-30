<?php

if (PHP_SAPI !== 'cli') throw new RuntimeException('fixture_cli_only');
$app = require __DIR__.'/bootstrap.php';
config(['billing_workflow.required'=>false]); // Synthetic fixture construction only; web server is a separate process.
use App\Models\{Facility, User, Staff, School, Child, UsageRecord, SupportRecord};
use Illuminate\Support\Facades\{Artisan, Hash};

$command = $argv[1] ?? '';
if ($command === 'reset') {
    // The database reuses user and facility IDs. Give the encrypted progress store
    // a new namespace for this test, shared by all its tabs, reloads and sessions.
    if (file_put_contents($dir.'/lesson-run', bin2hex(random_bytes(16)), LOCK_EX) !== 32) {
        throw new RuntimeException('browser_fixture_progress_unavailable');
    }
    // Guarded bootstrap forces this freshly allocated CI-only SQLite file.
    Artisan::call('migrate:fresh', ['--force'=>true]);
    foreach (['a','b'] as $tenant) {
        $facility = Facility::create(['designated_date' => '2020-04-01', 'service_type' => 'houday', 'name'=>'架空事業所'.$tenant,'capacity_per_day'=>10,'billing_type'=>'free','is_active'=>true]);
        foreach (['admin','leader','staff','inactive'] as $role) {
            $user = User::factory()->create([
                'name'=>'架空職員'.$tenant.'-'.$role, 'email'=>$role.'-'.$tenant.'@example.test',
                'password'=>Hash::make('Fixture-password-123!'),
            ]);
            Staff::create(['facility_id'=>$facility->id,'user_id'=>$user->id,'name'=>$user->name,
                'role'=>$role==='inactive'?'staff':$role,'is_active'=>$role!=='inactive']);
        }
        $school = School::create(['facility_id'=>$facility->id,'name'=>'架空学校'.$tenant,'school_type'=>'elementary']);
        foreach (['active','ended'] as $status) {
            $child = Child::create(['facility_id'=>$facility->id,'school_id'=>$school->id,
                'name'=>'架空児童'.$tenant.'-'.$status,'name_kana'=>'カクウジドウ',
                'birthdate'=>'2017-04-02','contract_start_date'=>'2026-04-01',
                'contract_status'=>$status,'allergy_note'=>'架空の配慮情報']);
            if ($status==='active') {
                foreach (['mon','tue','wed','thu','fri','sat'] as $day) {
                    $child->schedules()->create(['day_of_week'=>$day,'start_date'=>'2026-01-01','status'=>'regular']);
                }
            }
        }
    }
 } elseif ($command === 'school-times') {
    School::where('name','架空学校a')->firstOrFail()->update(['end_time_regular'=>'14:31:00','end_time_early'=>'12:05:00']);
 } elseif ($command === 'billing-evidence') {
    $child=Child::where('name','架空児童a-active')->firstOrFail();$child->update(['pickup_required'=>true]);
    $child->supportPlans()->create(['plan_date'=>'2026-04-01','planned_start_time'=>'14:00','planned_end_time'=>'17:00','planned_duration_minutes'=>180,
        'extension_plan'=>['enabled'=>true,'before_minutes'=>0,'after_minutes'=>60,'reason'=>'保護者の勤務','band'=>'ordinary','model'=>'standard']]);
 } elseif ($command === 'billing-unmatched-transport') {
    $facility = Facility::where('name', '架空事業所a')->sole();
    $period = \App\Models\BillingPeriod::where('facility_id', $facility->id)->where('year_month', '2026-07')->sole();
    $child = Child::where('facility_id', $facility->id)->where('name', '架空配布児童 02')->sole();
    $other = Child::where('facility_id', $facility->id)->where('name', '架空配布児童 01')->sole();
    $usage = UsageRecord::where('child_id', $other->id)->where('date', 'like', '2026-07%')->sole();
    $master = \App\Models\ServiceCodeMaster::create([
        'revision_date' => '2026-07-01', 'service_type' => 'houday', 'service_code' => '639981',
        'service_name' => '架空の迎え加算', 'unit_count' => 54, 'category' => 'addition',
        'valid_from' => '2026-07-01', 'conditions' => ['requires_pickup' => true],
    ]);
    $period->billingDetails()->where('child_id', $child->id)->sole()->dailyServiceRecords()->create([
        'usage_record_id' => $usage->id, 'service_code_master_id' => $master->id, 'service_code' => $master->service_code, 'units' => 54,
    ]);
 } elseif ($command === 'billing-confirmed-monthly-answer') {
    $facility = Facility::where('name', '架空事業所a')->sole();
    $child = Child::where('facility_id', $facility->id)->where('name', '架空配布児童 02')->sole();
    $actor = User::where('email', 'admin-a@example.test')->sole();
    $month = '2026-07';
    $keys = ['facility_id' => $facility->id, 'child_id' => $child->id, 'year_month' => $month,
        'actor_id' => $actor->id, 'basis_hash' => str_repeat('a', 64)];
    foreach ([1, 2] as $version) {
        $answer = \App\Models\BillingMonthlyReductionResolution::create($keys + ['service_type' => 'houday', 'evidence' => [
            'authority' => 'nhif', 'answered_by' => '架空県国保連', 'answer_date' => '2026-08-01',
            'reviewer' => $actor->name, 'reference' => '架空照会回答 第'.$version.'版',
            'reason' => '架空の回答で明細に記載する単位数を確認しました。', 'amounts' => ['63Z061' => 6],
        ]]);
    }
    \App\Models\BillingPreflightRecord::create($keys + ['kind' => 'finalize', 'result' => [
        'checks' => [], 'days' => ['2026-07-01'], 'level' => 'clear', 'monthly_reduction' => [
            'state' => 'manual', 'resolution_id' => $answer->id, 'units' => ['63Z061' => -6], 'zero_line_actions' => [],
        ],
    ]]);
    $period = \App\Models\BillingPeriod::where('facility_id', $facility->id)->where('year_month', $month)->sole();
    $period->billingDetails()->where('child_id', $child->id)->update(['status' => 'confirmed']);
    $period->update(['status' => 'confirmed']);
 } elseif ($command === 'billing-designation-history') {
    $facility = Facility::where('name', '架空事業所a')->sole();
    $actor = User::where('email', 'admin-a@example.test')->sole();
    \Illuminate\Support\Facades\DB::transaction(function () use ($facility, $actor) {
        Facility::whereKey($facility->id)->lockForUpdate()->firstOrFail();
        $review = app(\App\Services\Billing\BillingNewDesignationRate::class);
        foreach ([1, 2] as $version) {
            $review->record($facility->id, 'houday', '2026-07', 0, $actor, [
                'designated_on' => '2020-04-01', 'opened_on' => '2020-04-02', 'exception' => 'none',
                'reference' => '架空事業所台帳 第'.$version.'版', 'reason' => '架空の台帳で指定日と事業開始日を照合しました。',
            ]);
        }
    });
 } elseif (in_array($command,['billing-board','billing-workflow','billing-workflow-no-bill','billing-workflow-issues','billing-recalculate','billing-paperwork','billing-paperwork-waiver','billing-paperwork-other','billing-reservation-review','billing-extension-review','billing-monthly-reduction'],true)) {
    require_once base_path('tests/Fixtures/guardian-print.php');
    $flowFixture=guardianPrintFixture(Facility::where('name','架空事業所a')->firstOrFail(),$command==='billing-board'?3:2);
    $flowFixture['period']->update(['status'=>'draft']);
    $flowFixture['period']->billingDetails()->update(['status'=>'draft']);
    // Ordinary workflow cases have valid office settings and staffing. Dedicated commands introduce each fault.
    $ordinaryFacility=Facility::where('name','架空事業所a')->firstOrFail();
    $ordinaryFacility->update(['facility_code'=>'1234567890','area_category_code'=>'01']);
    $ordinaryShift=\App\Models\MonthlyShift::firstOrCreate(['facility_id'=>$ordinaryFacility->id,'year'=>2026,'month'=>7]);
    foreach(['leader','staff'] as $ordinaryRole){
        $ordinaryStaff=Staff::where('facility_id',$ordinaryFacility->id)->where('role',$ordinaryRole)->firstOrFail();
        \App\Models\ShiftEntry::firstOrCreate(['monthly_shift_id'=>$ordinaryShift->id,'staff_id'=>$ordinaryStaff->id,'date'=>'2026-07-01'],['work_type'=>'日勤']);
    }

    if($command==='billing-board'){
        $facility=Facility::where('name','架空事業所a')->firstOrFail();$facility->update(['facility_code'=>'1234567890','area_category_code'=>'01']);
        $flowFixture['period']->update(['year_month'=>'2026-11']);
        foreach($flowFixture['invoices'] as $invoice)$invoice->update(['year_month'=>'2026-11','paid_amount'=>0,'paid_at'=>null,'payment_status'=>'unpaid']);
        foreach($flowFixture['children'] as $child){UsageRecord::where('child_id',$child->id)->get()->each(fn($record)=>$record->update(['date'=>'2026-11-30']));\Illuminate\Support\Facades\DB::table('child_school_days')->where('child_id',$child->id)->update(['date'=>'2026-11-30']);}
        $shift=\App\Models\MonthlyShift::create(['facility_id'=>$facility->id,'year'=>2026,'month'=>11]);
        foreach(['leader','staff'] as $role){$staff=Staff::where('facility_id',$facility->id)->where('role',$role)->firstOrFail();\App\Models\ShiftEntry::create(['monthly_shift_id'=>$shift->id,'staff_id'=>$staff->id,'date'=>'2026-11-30','work_type'=>'日勤']);}
    }
    if($command==='billing-workflow-no-bill')$flowFixture['period']->delete();
    if ($command === 'billing-monthly-reduction') {
        $flowFixture['invoices'][0]->update(['payment_status'=>'unpaid','paid_at'=>null,'paid_amount'=>0,'payment_method'=>null]);
        \App\Models\ServiceCodeMaster::where('service_code','999902')->update(['unit_count'=>650]);
        $base = ['facility_id'=>$ordinaryFacility->id, 'service_type'=>'houday', 'review_month'=>'2026-07', 'scope_id'=>0];
        \App\Models\BillingReductionEvidence::create($base + ['kind'=>'scope','evidence'=>[
            'designation'=>'standard','units'=>1,'capacity'=>10,'open_days'=>1,'complete'=>true,
        ]]);
        \App\Models\BillingReductionEvidence::create($base + ['kind'=>'bcp','evidence'=>[
            'state'=>'deficient','first_month'=>'2026-06','reference'=>'架空の業務継続計画の照合',
        ]]);
        app(\App\Services\Billing\BillingCalculationService::class)->calculateMonthlyBilling($ordinaryFacility->id, '2026-07');
    }
    if ($command === 'billing-extension-review') {
        $child = $flowFixture['children'][0];
        $flowFixture['invoices'][0]->update(['payment_status'=>'unpaid','paid_at'=>null,'paid_amount'=>0,'payment_method'=>null]);
        $child->supportPlans()->sole()->update([
            'planned_start_time'=>'14:00','planned_end_time'=>'17:00','planned_duration_minutes'=>180,
            'guardian_agreement'=>true,'guardian_agreement_date'=>'2026-06-01',
            'extension_plan'=>['enabled'=>true,'reason'=>'架空の延長希望','before_minutes'=>0,'after_minutes'=>60,'model'=>'standard','band'=>'ordinary'],
        ]);
        UsageRecord::where('child_id',$child->id)->sole()->update([
            'check_in_time'=>'14:00','check_out_time'=>'18:00',
            'billing_context'=>['extension_requested'=>true,'after_minutes'=>60,'after_children'=>1,'after_staff'=>2,'after_qualified'=>1,
                'extension_confirmed'=>true,'requirements_confirmed'=>true,'transport_excluded'=>true,'opening_minutes'=>360],
        ]);
        $master = \App\Models\ServiceCodeMaster::create(['service_type'=>'houday','service_code'=>'999974','service_name'=>'架空延長支援加算',
            'category'=>'addition','unit_count'=>92,'revision_date'=>'2026-01-01','valid_from'=>'2026-01-01','conditions'=>['extension_tier'=>'standard']]);
        \App\Models\FacilityServiceSetting::create(['facility_id'=>$ordinaryFacility->id,'service_code_master_id'=>$master->id,'is_enabled'=>true,'effective_from'=>'2026-01-01']);
        $qualified = Staff::where('facility_id',$ordinaryFacility->id)->where('role','leader')->sole();
        $qualified->qualifications()->create(['qualification'=>'hoikushi']);
        $ordinaryShift->entries()->where('staff_id',$qualified->id)->update(['start_time'=>'14:00']);
    }
    if ($command === 'billing-reservation-review') {
        $ordinaryFacility->update(['yoyaku_business_id' => 802, 'yoyaku_api_token' => 'synthetic-token']);
        $flowFixture['children'][0]->update(['yoyaku_user_id' => 8021]);
        $scope = app(\App\Services\Billing\ReservationAttendanceReview::class)->scope($ordinaryFacility);
        \App\Models\BillingReservationSnapshot::create(['facility_id' => $ordinaryFacility->id, 'year_month' => '2026-07',
            'evidence' => ['scope' => $scope, 'days' => ['2026-07-01' => [
                'status' => 'loaded', 'verified_accounts' => [8021],
                'bookings' => [8021 => [['start' => '15:00', 'end' => '16:55']]],
            ]]],
        ]);
    }
    if($command==='billing-recalculate'){
        $detail=$flowFixture['period']->billingDetails()->where('child_id',$flowFixture['children'][1]->id)->firstOrFail();
        \App\Models\ErrorClaim::create(['facility_id'=>$detail->billingPeriod->facility_id,'billing_detail_id'=>$detail->id,'original_year_month'=>'2026-07','child_id'=>$detail->child_id,'claim_type'=>'partial_correction','reason'=>'架空の再計算確認用','status'=>'draft']);
    }
    if(str_starts_with($command,'billing-paperwork')){
        $child=$flowFixture['children'][0];$facility=Facility::findOrFail($child->facility_id);$facility->update(['facility_code'=>'1234567890']);
        foreach($flowFixture['invoices'] as $invoice)$invoice->update(['payment_status'=>'unpaid','paid_amount'=>0,'paid_at'=>null]);
        $cert=$child->recipientCertificates()->firstOrFail();$cert->update(['is_cap_management_target'=>true,'cap_managing_facility_id'=>$command==='billing-paperwork-other'?null:$facility->id]);
        $external=\App\Models\ExternalFacility::create(['facility_id'=>$facility->id,'name'=>'架空書類連携先','facility_number'=>'9876543210','service_type'=>'after_school']);$cert->externalFacilities()->attach($external->id);
        if($command==='billing-paperwork-waiver'){
            $cert->update(['copayment_cap_monthly'=>50]);
            $flowFixture['period']->billingDetails()->where('child_id',$child->id)->sole()->update(['copayment_cap'=>50,'copayment_cap_applied'=>50,'insurance_amount'=>950]);
        }
    }
    if($command==='billing-workflow-issues'){
        foreach($flowFixture['children'] as $child)UsageRecord::where('child_id',$child->id)->update(['check_out_time'=>null]);
        $flowFixture['children'][0]->recipientCertificates()->firstOrFail()->update(['is_cap_management_target'=>true]);
        $self=$flowFixture['children'][1];$cert=$self->recipientCertificates()->firstOrFail();
        $cert->update(['is_cap_management_target'=>true,'cap_managing_facility_id'=>$self->facility_id]);
        $external=\App\Models\ExternalFacility::create(['facility_id'=>$self->facility_id,'name'=>'架空一覧表提出先','facility_number'=>'9876543210','service_type'=>'after_school']);
        $cert->externalFacilities()->attach($external->id);
    }
 } elseif ($command === 'billing-household-candidates') {
    $family = Child::where('facility_id', Facility::where('name','架空事業所a')->sole()->id)
        ->whereIn('name', ['架空配布児童 01','架空配布児童 02'])->orderBy('id')->get();
    $family[1]->guardians()->attach($family[0]->guardians()->firstOrFail()->id, ['is_primary'=>false]);
 } elseif ($command === 'billing-recalculate-change-paid') {
    $invoice=\App\Models\GuardianInvoice::where('payment_status','partial')->firstOrFail();
    $record=UsageRecord::where('child_id',$invoice->child_id)->firstOrFail()->replicate();$record->date='2026-07-02';$record->save();
    \Illuminate\Support\Facades\DB::table('child_school_days')->insert(['facility_id'=>$invoice->facility_id,'child_id'=>$invoice->child_id,'date'=>'2026-07-02','is_school_day'=>true,'created_at'=>now(),'updated_at'=>now()]);
 } elseif ($command === 'billing-december-gap') {
    $child=Child::where('name','【練習】普段の月 01')->sole();
    UsageRecord::where('child_id',$child->id)->whereDate('date','2026-12-03')->sole()->update(['check_out_time'=>null]);
    echo json_encode(['id'=>$child->id]);exit(0);
 } elseif ($command === 'billing-unrecorded-day') {
    $office=Facility::where('name','架空事業所a')->sole();
    $child=Child::where('facility_id',$office->id)->where('name','架空配布児童 01')->sole();
    \Illuminate\Support\Facades\DB::table('daily_transport_assignments')->insert([
        'facility_id'=>$office->id,'child_id'=>$child->id,'staff_id'=>Staff::where('facility_id',$office->id)->firstOrFail()->id,
        'service_date'=>'2026-11-28','direction'=>'pickup','scheduled_time'=>'14:30','location'=>'学校','created_at'=>now(),'updated_at'=>now()]);
    echo json_encode(['id'=>$child->id]);exit(0);
 } elseif ($command === 'billing-concurrent-review') {
    $office=Facility::where('name','架空事業所a')->sole();
    $child=Child::where('facility_id',$office->id)->where('name','架空配布児童 01')->sole();
    $detail=\App\Models\BillingDetail::where('child_id',$child->id)->sole();
    $base=['facility_id'=>$office->id,'child_id'=>$child->id,'billing_detail_id'=>$detail->id];
    foreach(['架空の返戻Ａ','架空の返戻Ｂ'] as $reason){
        \App\Models\ClaimReturn::create($base+['year_month'=>'2026-11','status'=>'returned','original_amount'=>900,
            'return_reason'=>$reason,'received_at'=>'2026-12-01']);
    }
    \App\Models\ErrorClaim::create($base+['original_year_month'=>'2026-11','claim_type'=>'partial_correction','reason'=>'架空の申立Ｃ','status'=>'draft']);
    echo json_encode(['id'=>$child->id]);exit(0);
 } elseif ($command === 'billing-december-review') {
    $office=Facility::where('name','架空事業所a')->sole();
    $child=Child::where('facility_id',$office->id)->where('name','架空配布児童 01')->sole();
    $child->update(['name'=>'【練習】普段の月 01']);
    $record=UsageRecord::where('child_id',$child->id)->sole();
    foreach(range(1,4) as $day){
        $copy=$record->replicate();
        $copy->fill(['date'=>'2026-12-0'.$day,'check_in_time'=>'15:00','check_out_time'=>'17:00'])->save();
    }
    echo json_encode(['id'=>$child->id]);exit(0);
 } elseif ($command === 'billing-december-third') {
    $office=Facility::where('name','架空事業所a')->sole();
    $child=Child::where('facility_id',$office->id)->where('name','架空配布児童 03')->sole();
    $child->update(['name'=>'【練習】普段の月 03']);
    $record=UsageRecord::where('child_id',$child->id)->sole();
    foreach(range(1,4) as $day){
        $copy=$record->replicate();
        $copy->fill(['date'=>'2026-12-0'.$day,'check_in_time'=>'15:00','check_out_time'=>'17:00'])->save();
    }
    \Illuminate\Support\Facades\DB::table('daily_transport_assignments')->insert([
        'facility_id'=>$office->id,'child_id'=>$child->id,'staff_id'=>Staff::where('facility_id',$office->id)->firstOrFail()->id,
        'service_date'=>'2026-12-05','direction'=>'pickup','scheduled_time'=>'14:30','location'=>'学校','created_at'=>now(),'updated_at'=>now()]);
    echo json_encode(['id'=>$child->id]);exit(0);
 } elseif ($command === 'billing-close-future') {
    $first=now('Asia/Tokyo')->startOfMonth()->addMonth();$month=$first->format('Y-m');$date=$first->toDateString();
    $facility=Facility::where('name','架空事業所a')->firstOrFail();
    \App\Models\BillingPeriod::where('facility_id',$facility->id)->where('year_month','2026-11')->sole()->update(['year_month'=>$month]);
    \App\Models\GuardianInvoice::where('facility_id',$facility->id)->where('year_month','2026-11')->get()->each(fn($i)=>$i->update(['year_month'=>$month]));
    $ids=Child::where('facility_id',$facility->id)->where('name','like','架空配布児童%')->pluck('id');
    UsageRecord::where('facility_id',$facility->id)->whereIn('child_id',$ids)->get()->each(fn($r)=>$r->update(['date'=>$date]));
    \Illuminate\Support\Facades\DB::table('child_school_days')->where('facility_id',$facility->id)->whereIn('child_id',$ids)->update(['date'=>$date]);
    echo json_encode(['month'=>$month,'close_label'=>$first->copy()->addMonth()->format('Y年n月j日')],JSON_THROW_ON_ERROR);exit(0);
 } elseif ($command === 'billing-ux-staffing') {
    $facility=Facility::where('name','架空事業所a')->firstOrFail();
    \App\Models\ShiftEntry::whereHas('monthlyShift',fn($q)=>$q->where('facility_id',$facility->id))->whereHas('staff',fn($q)=>$q->where('role','staff'))->delete();
 } elseif ($command === 'billing-ux-shift-change') {
    $facility=Facility::where('name','架空事業所a')->firstOrFail();\App\Models\ShiftEntry::whereHas('monthlyShift',fn($q)=>$q->where('facility_id',$facility->id)->where('year',2026)->where('month',11))->whereDate('date','2026-11-30')->firstOrFail()->update(['start_time'=>'09:00']);
 } elseif ($command === 'billing-ux-bad-facility') {
    Facility::where('name','架空事業所a')->firstOrFail()->update(['facility_code'=>'12','area_category_code'=>null]);
 } elseif ($command === 'billing-ux-missing-certificate') {
    $child=Child::where('name','架空配布児童 01')->firstOrFail();$child->recipientCertificates()->firstOrFail()->update(['valid_from'=>'2026-12-01']);
    $child->recipientCertificates()->create(['status'=>'expired','valid_from'=>'2026-01-01','valid_to'=>'2026-10-31','service_type'=>'houday']);
    $child->recipientCertificates()->create(['status'=>'pending','valid_from'=>'2026-11-01','valid_to'=>'2026-11-30','service_type'=>'houday']);
 } elseif (in_array($command,['billing-ux-charge-change','billing-ux-refund-change'],true)) {
    $child=Child::where('name','架空配布児童 01')->firstOrFail();
    \App\Models\GuardianInvoice::where('child_id',$child->id)->sole()->update(['paid_amount'=>100,'payment_status'=>'paid','paid_at'=>'2026-12-01']);
    $child->recipientCertificates()->firstOrFail()->update(['copayment_rate'=>$command==='billing-ux-charge-change'?20:5]);
 } elseif ($command === 'billing-ux-overpay') {
    $invoice=\App\Models\GuardianInvoice::orderBy('id')->firstOrFail();$invoice->update(['paid_amount'=>800,'copayment_amount'=>200,'total_amount'=>200,'payment_status'=>'paid','paid_at'=>'2026-07-10']);
 } elseif ($command === 'billing-ux-change-cap') {
    Child::where('name','架空配布児童 01')->sole()->recipientCertificates()->sole()->update(['copayment_cap_monthly'=>5000]);
 } elseif ($command === 'billing-ux-duplicate') {
    foreach(Child::where('name','like','架空配布児童%')->orderBy('id')->get() as $child)$child->update(['name'=>'【架空】同名児童','name_kana'=>'ドウメイ']);
 } elseif ($command === 'guardian-print') {
    require_once base_path('tests/Fixtures/guardian-print.php');
    $printFacility=Facility::where('name','架空事業所a')->firstOrFail();$printFixture=guardianPrintFixture($printFacility);
    $printFixture['period']->update(['status'=>'completed','submitted_at'=>'2026-08-10','payment_decided_at'=>'2026-09-15','payment_decided_amount'=>1800]);
    $evidence=app(\App\Services\Billing\BillingWorkflow::class)->overview($printFacility->id,'2026-07',false);
    foreach($evidence['actual_children'] as $row){$detail=$printFixture['period']->billingDetails()->where('child_id',$row['child_id'])->sole();
        \App\Models\BillingChildCase::create(['facility_id'=>$printFacility->id,'child_id'=>$row['child_id'],'year_month'=>'2026-07','revision'=>1,
            'closed_hash'=>$row['hash'],'closed_snapshot'=>$row['snapshot'],'closed_at'=>'2026-08-01','finalized_at'=>'2026-08-10','submitted_at'=>'2026-08-10',
            'grant_amount'=>(int)$detail->insurance_amount,'grant_date'=>'2026-09-15']);}

 } elseif ($command === 'transport-summary') {
    $own=Child::where('name','架空児童a-active')->firstOrFail();
    $staff=Staff::where('facility_id',$own->facility_id)->where('role','staff')->firstOrFail();
    $assistant=Staff::where('facility_id',$own->facility_id)->where('role','leader')->firstOrFail();
    $second=Child::create(['facility_id'=>$own->facility_id,'school_id'=>$own->school_id,'name'=>'同乗の第二児童','contract_status'=>'active']);
    foreach ([$own,$second] as $child) {
        UsageRecord::create(['facility_id'=>$child->facility_id,'child_id'=>$child->id,'date'=>'2026-07-01','status'=>'attended']);
        foreach (['pickup','dropoff'] as $direction) {
            \Illuminate\Support\Facades\DB::table('daily_transport_assignments')->insert([
                'facility_id'=>$child->facility_id,'child_id'=>$child->id,'staff_id'=>$staff->id,'assistant_staff_id'=>$assistant->id,
                'service_date'=>'2026-07-01','direction'=>$direction,'scheduled_time'=>$direction==='pickup'?'14:30':'17:30',
                'location'=>$direction==='pickup'?'学校':'自宅','created_at'=>now(),'updated_at'=>now()]);
        }
    }
 } elseif (in_array($command, ['attendance-roster','monthly-review','attendance-seconds'], true)) {
    $own=Child::where('name','架空児童a-active')->firstOrFail();
    foreach (['第二児童','第三児童'] as $name) {
        Child::create(['facility_id'=>$own->facility_id,'school_id'=>$own->school_id,
            'name'=>$name,'name_kana'=>$name,'contract_status'=>'active','allergy_note'=>'卵アレルギー']);
    }
    foreach (Child::where('contract_status','active')->get() as $child) {
        UsageRecord::create(['facility_id'=>$child->facility_id,'child_id'=>$child->id,
            'date'=>'2026-12-02','status'=>'attended','memo'=>'元の記録','billing_target'=>$command==='attendance-roster'||$child->id===$own->id]);
    }
    if ($command === 'attendance-seconds') {
        UsageRecord::where('child_id', $own->id)->whereDate('date','2026-12-02')->sole()
            ->update(['check_in_time'=>'15:30:45','check_out_time'=>'17:30:20']);
    }
} elseif ($command === 'legacy-attendance-times') {
    $child=Child::where('name','架空児童a-active')->firstOrFail();
    UsageRecord::create(['facility_id'=>$child->facility_id,'child_id'=>$child->id,
        'date'=>'2026-07-01','status'=>'attended','check_in_time'=>'14:31','check_out_time'=>'17:33']);
 } elseif ($command === 'morning-entry') {
    $child=Child::where('name','架空児童a-active')->firstOrFail();
    $note=new \App\Models\ContactNote(['facility_id'=>$child->facility_id,'child_id'=>$child->id,'date'=>'2026-07-01',
        'guardian_submitted_at'=>now(),'guardian_comment'=>'架空の利用前の体調連絡','home_temperature'=>'36.6']);
    $note->guardian_source_revision=1; $note->save();
 } elseif (in_array($command, ['school-calendar', 'school-calendar-bulk'], true)) {
    $child=Child::where('name','架空児童a-active')->firstOrFail();
    \App\Models\RecipientCertificate::create(['child_id'=>$child->id,'status'=>'active','valid_from'=>'2026-01-01','valid_to'=>'2026-12-31','service_type'=>'houday','certificate_number'=>'1234567890']);
    $younger=Child::create(['facility_id'=>$child->facility_id,'name'=>'架空の児発児童','contract_status'=>'active']);
    \App\Models\RecipientCertificate::create(['child_id'=>$younger->id,'status'=>'active','valid_from'=>'2026-01-01','valid_to'=>'2026-12-31','service_type'=>'jidou','certificate_number'=>'1234567891']);
    if ($command === 'school-calendar-bulk') {
        $other=Child::create(['facility_id'=>$child->facility_id,'name'=>'架空の一括設定対象外児童','contract_status'=>'active']);
        \App\Models\RecipientCertificate::create(['child_id'=>$other->id,'status'=>'active','valid_from'=>'2026-01-01','valid_to'=>'2026-12-31','service_type'=>'houday','certificate_number'=>'1234567892']);

    }
} elseif ($command === 'school-calendar-concurrent') {
    $child=Child::where('name','架空児童a-active')->firstOrFail();
    \Illuminate\Support\Facades\DB::table('school_calendar_months')->insert(['facility_id'=>$child->facility_id,'month'=>'2026-07','revision'=>1,'created_at'=>now(),'updated_at'=>now()]);
    \Illuminate\Support\Facades\DB::table('child_school_days')->insert(['facility_id'=>$child->facility_id,'child_id'=>$child->id,'date'=>'2026-07-01','is_school_day'=>false,'created_at'=>now(),'updated_at'=>now()]);
 } elseif ($command === 'contact-delivery') {
    $facility=Facility::where('name','架空事業所a')->firstOrFail();
    $facility->update(['yoyaku_business_id'=>77,'yoyaku_api_token'=>'synthetic-private-token']);
    $child=Child::where('name','架空児童a-active')->firstOrFail();$child->update(['yoyaku_user_id'=>501]);
    $note=\App\Models\ContactNote::create(['facility_id'=>$facility->id,'child_id'=>$child->id,'date'=>'2026-07-01',
        'status'=>'published','published_at'=>now(),'guardian_message'=>'架空の公開連絡帳']);
    $note->forceFill(['delivery_error_code'=>'authentication'])->save();
} elseif ($command === 'contact-delivery-complete') {
    \Illuminate\Support\Facades\Http::fake(['*'=>\Illuminate\Support\Facades\Http::response(['ok'=>true])]);
    $note=\App\Models\ContactNote::where('guardian_message','架空の公開連絡帳')->firstOrFail();
    (new \App\Jobs\PushContactNote($note->id))->handle(app(\App\Services\YoyakuApiService::class));
} elseif ($command === 'contact-notes') {
    foreach (['a','b'] as $tenant) {
        $child=Child::where('name','架空児童'.$tenant.'-active')->firstOrFail();
        \App\Models\ContactNote::create(['facility_id'=>$child->facility_id,'child_id'=>$child->id,'date'=>'2026-07-01',
            'status'=>'published','published_at'=>now(),'guardian_message'=>'架空の公開連絡帳','guardian_comment'=>'架空の家庭返信']);
    }
} elseif ($command === 'no-special-notes') {
    $own=Child::where('name','架空児童a-active')->firstOrFail();
    $own->update(['allergy_note'=>'【架空】特記事項なし']);
    Child::create(['facility_id'=>$own->facility_id,'name'=>'注意児童','name_kana'=>'チュウイ','contract_status'=>'active','allergy_note'=>'卵アレルギー']);
    foreach (Child::where('facility_id',$own->facility_id)->where('contract_status','active')->get() as $child) {
        UsageRecord::create(['facility_id'=>$child->facility_id,'child_id'=>$child->id,'date'=>'2026-07-01','status'=>'attended']);
    }
} elseif ($command === 'daily-activity') {
    $facility=Facility::where('name','架空事業所a')->firstOrFail();
    $activity = new \App\Models\DailyActivityPlan(['activity_date'=>'2026-07-01','category'=>'support','title'=>'架空の読み聞かせ','materials'=>'絵本']);
    $activity->facility_id = $facility->id;
    $activity->save();
} elseif ($command === 'billing-practice') {
    // Demo-like approximate master in the private CI database; the practice creator itself never adds codes.
    Artisan::call('db:seed',['--class'=>'ServiceCodeMasterSeeder','--force'=>true]);
    $practiceResult=app(\App\Support\BillingPracticeData::class)->create('2026-11','Fixture-password-123!');
} elseif ($command === 'shift-demo') {
    $demoResult=app(\App\Support\ShiftDemoData::class)->create('2026-12','Fixture-password-123!');
} elseif (!in_array($command,['snapshot','billing-recalculate-state'],true)) {
    throw new RuntimeException('fixture_command_refused');
}
// All values belong to synthetic data in the private CI database.
echo json_encode([
    'billing_recalculation'=>$command==='billing-recalculate-state'?[
        'details'=>\App\Models\BillingDetail::orderBy('id')->get(['id','billing_period_id','child_id','total_amount','copayment_amount']),
        'invoices'=>\App\Models\GuardianInvoice::orderBy('id')->get(['id','billing_detail_id','payment_status','paid_amount','copayment_amount']),
        'errors'=>\App\Models\ErrorClaim::orderBy('id')->get(['id','billing_detail_id','reason','status']),
        'daily_count'=>\App\Models\DailyServiceRecord::count(),
        'foreign_keys'=>\Illuminate\Support\Facades\DB::select('PRAGMA foreign_key_check'),
    ]:null,
    'shift_demo'=>$demoResult??null,
    'billing_practice'=>$practiceResult??null,
    'facilities'=>Facility::orderBy('id')->get(['id','name']),
    'staff'=>Staff::orderBy('id')->get(['id','facility_id','name','role','is_active']),
    'schools'=>School::orderBy('id')->get(['id','facility_id','name']),
    'children'=>Child::withTrashed()->orderBy('id')->get(['id','facility_id','school_id','name','birthdate','contract_start_date','contract_status','deleted_at']),
    'schedules'=>\App\Models\ChildSchedule::orderBy('id')->get(['child_id','day_of_week']),
    'usage'=>UsageRecord::withTrashed()->orderBy('id')->get(['id','child_id','facility_id','status','date','deleted_at','check_in_time','check_out_time','billing_context','pickup_done','dropoff_done']),
    'support'=>SupportRecord::orderBy('id')->get(['id','child_id','usage_record_id','staff_id','behavior_note']),
    'notes'=>\App\Models\ContactNote::orderBy('id')->get(['id','facility_id','child_id','status','withdrawn_at','published_at','guardian_message','guardian_comment','guardian_checked_at','guardian_checked_revision','guardian_confirmed_at']),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
