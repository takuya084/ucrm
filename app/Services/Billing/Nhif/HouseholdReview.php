<?php
namespace App\Services\Billing\Nhif;

use App\Models\{Child, AuditLog, Facility};
use App\Services\Billing\{BillingClaimScope,IssueCatalog};
use Illuminate\Support\Facades\{Crypt,DB};
use Illuminate\Validation\ValidationException;

final class HouseholdReview
{
    public function states(int $facility,string $month,array $ids): array
    {
        $relations=DB::table('child_guardian_relations as r')->join('children as c','c.id','=','r.child_id')
            ->where('c.facility_id',$facility)->orderBy('r.child_id')->get(['r.child_id','r.guardian_id'])
            ->groupBy('guardian_id')->filter(fn($rows)=>$rows->pluck('child_id')->unique()->count()>1);
        $reviews=DB::table('nhif_household_reviews')->where('facility_id',$facility)->where('month','<=',$month)
            ->whereIn('child_id',$ids)->orderByDesc('month')->orderByDesc('revision')->get()->groupBy('child_id');
        $out=[];
        foreach ($ids as $id) {
            $links=$relations->filter(fn($rows)=>$rows->contains('child_id',$id))->keys()->sort()->values()->all();
            $siblings=$relations->only($links)->flatten(1)->pluck('child_id')->unique()->sort()->values()->all();
            $signature=hash('sha256',json_encode([$links,$siblings]));
            $last=$reviews->get($id)?->first();
            $prior=$last?json_decode(Crypt::decryptString($last->payload),true,flags:JSON_THROW_ON_ERROR):[];
            $current=$last?->month===$month && ($prior['signature']??null)===$signature;
            $status=$current ? $prior['status'] : (($links || ($prior['status']??'')==='managed')?'unknown':'none');
            $out[$id]=['child_id'=>(int)$id,'status'=>$status,'revision'=>$last?->month===$month?(int)$last->revision:0,
                'previous_main'=>$prior['main']??null,'linked'=>$links !== [],'signature'=>$signature,'token'=>hash('sha256',$signature.'|'.$last?->id.'|'.$id.'|'.$month)];
        }
        return $out;
    }

    public function assertIndividual(int $facility,string $month,array $ids): void
    {
        foreach ($this->states($facility,$month,$ids) as $row) {
            if (in_array($row['status'],['managed','unknown'],true)) {
                IssueCatalog::raise('nhif_household_pending',['month'=>$month,'child_id'=>$row['child_id']]);
            }
        }
    }

    public function record(int $facility,string $month,array $input,int $user): void
    {
        DB::transaction(function () use ($facility,$month,$input,$user) {
            Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
            $ids=array_map('intval',$input['children']);
            sort($ids);
            $members=Child::where('facility_id',$facility)->whereIn('id',$ids)->lockForUpdate()->get();
            abort_unless($members->count()===count($ids),404);
            $states=$this->states($facility,$month,$ids);
            $main=isset($input['main'])?(int)$input['main']:null;
            $managed=$input['status']==='managed';
            if ($managed && (!in_array($main,$ids,true) || (count($ids)<2 && !$input['external']))) {
                throw ValidationException::withMessages(['children'=>'主となる児童と対象児童を確認してください。']);
            }
            if (!$managed && (count($ids)!==1 || $input['external'] || $main)) {
                throw ValidationException::withMessages(['children'=>'対象外の確認は児童ごとに行ってください。']);
            }
            foreach ($members as $child) {
                $row=$states[$child->id];
                if (!hash_equals($row['token'],(string)($input['tokens'][$child->id]??'')) ||
                    BillingClaimScope::locked($facility,$month,$child->id) ||
                    \App\Models\BillingDetail::where('child_id',$child->id)->whereIn('status',NhifClaimBasis::LOCKED_STATUSES)
                        ->whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facility)->where('year_month',$month))->exists()) {
                    throw ValidationException::withMessages(['children'=>'確認済みの状態が変化したか、請求が確定しています。再読込してください。']);
                }
                if ((($row['previous_main'] && $row['previous_main']!==$main) || $row['revision']) && blank($input['reason']??null)) {
                    throw ValidationException::withMessages(['reason'=>'前回の判定・主児童を変更する場合は理由を記録してください。']);
                }
                if ($row['status']==='managed') {
                    $old=DB::table('nhif_household_reviews')->where('facility_id',$facility)->where('child_id',$child->id)
                        ->where('month',$month)->orderByDesc('revision')->value('payload');
                    if (!$managed || json_decode(Crypt::decryptString($old),true)['members']!==$ids) {
                        throw ValidationException::withMessages(['children'=>'登録済みの世帯を分割できません。訂正の照合を依頼してください。']);
                    }
                }
                $data=['status'=>$input['status'],'main'=>$main,'members'=>$ids,'external'=>$input['external'],
                    'signature'=>$row['signature'],'reason'=>$input['reason']??null,'certificate_checked'=>$input['certificate_checked'],
                    'guardian_checked'=>$input['guardian_checked'],'municipality_checked'=>$input['municipality_checked']];
                $id=DB::table('nhif_household_reviews')->insertGetId(['facility_id'=>$facility,'child_id'=>$child->id,'month'=>$month,
                    'revision'=>$row['revision']+1,'reviewer_id'=>$user,'created_at'=>now(),
                    'payload'=>Crypt::encryptString(json_encode($data,JSON_THROW_ON_ERROR))]);
                AuditLog::record('billing.household.reviewed',$child,null,['review_id'=>$id,'month'=>$month]);
            }
        });
    }
}
