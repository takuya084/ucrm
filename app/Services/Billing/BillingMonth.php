<?php
namespace App\Services\Billing;
use Illuminate\Http\Request;
final class BillingMonth
{
 public static function resolve(Request $request, bool $previous=false):string {
  $fallback=now('Asia/Tokyo')->startOfMonth();if($previous)$fallback->subMonth();
  $facility=$request->user()?->staff?->facility_id;
  $key='billing_work_month.'.$facility;
  $month=$request->input('month',$request->session()->get($key,$fallback->format('Y-m')));
  validator(['month'=>$month],['month'=>['required','date_format:Y-m']])->validate();
  $request->session()->put($key,$month);return $month;
 }
 public static function label(string $month):string {
  $date=\Carbon\Carbon::createFromFormat('!Y-m',$month,'Asia/Tokyo');
  return $date->format('Y年n月').'利用分（'.$date->copy()->addMonth()->day(config('billing_workflow.submission_day'))->format('n月j日').'提出）';
 }
 public static function remember(Request $request,string $month):void {
  if(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month))$request->session()->put('billing_work_month.'.$request->user()?->staff?->facility_id,$month);
 }
}
