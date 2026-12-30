<?php

namespace App\Services\Billing\Practice;

use App\Services\Billing\{BillingFlow, BillingGuide};

/** A fictional month. Only completed operation IDs enter the private practice snapshot. */
final class BoardMonth
{
    public const KEY = 'board_month';
    public const MONTH = '2026-11';
    public const LABELS = [
        'close'=>'ui_0e066a6038', 'calc'=>'ui_36621d7431', 'finalize'=>'ui_e540762a27',
        'send'=>'ui_2980656b4d', 'accept'=>'ui_96a219cb09', 'invoice'=>'ui_3b52a58d91',
        'deliver'=>'ui_bf338987d4', 'paid'=>'ui_af24deee0d', 'grant'=>'ui_d5f282a925', 'notify'=>'ui_3338004dc9',
    ];
    private const CLAIMS = ['a'=>[1464,13176], 'b'=>[604,5436]];
    private const DATES = ['send'=>'2026-12-07','accept'=>'2026-12-08','deliver'=>'2026-12-11',
        'paid'=>'2026-12-18','grant'=>'2027-01-15','notify'=>'2027-01-18'];

    private static function available(array $done): array
    {
        foreach (['close'=>1,'calc'=>2,'household'=>3,'finalize'=>4,'send'=>4] as $step=>$stage) {
            if (!isset($done[$step])) return [$step=>$stage];
        }
        $actions=[];
        foreach (self::CLAIMS as $child=>$_) {
            if (!isset($done["accept.$child"])) $actions["accept.$child"]=5;
        }
        if (!isset($done['invoice'])) $actions['invoice']=6;
        elseif (!isset($done['deliver'])) $actions['deliver']=6;
        if (isset($done['invoice'])) foreach (self::CLAIMS as $child=>$_) {
            if (!isset($done["paid.$child"])) $actions["paid.$child"]=7;
        }
        foreach (self::CLAIMS as $child=>$_) {
            if (!isset($done["grant.$child"])) $actions["grant.$child"]=8;
        }
        if (isset($done['grant.a'],$done['grant.b']) && !isset($done['notify'])) $actions['notify']=9;
        return $actions;
    }

    public static function apply(array &$runs, array $cmd): ?string
    {
        $run=$runs[self::KEY]??null;
        if ($cmd['op']==='restart' || ($cmd['op']==='start' && (!$run || $run['finished']))) {
            $runs[self::KEY]=['completed'=>$run['completed']??false,'finished'=>false,'done'=>[]];
            return null;
        }
        if (!$run || $run['finished']) return '練習一覧から開始してください。';
        if ($cmd['op']==='resume') return null;
        if ($cmd['op']!=='submit' || $cmd['period']!==self::MONTH) return '練習の利用月を確認してください。';
        $step=$cmd['step'];
        $child=$cmd['child'];
        $id=$child==='group' ? $step : "$step.$child";
        if (str_contains($step,'.') || (self::available($run['done'])[$id]??null)!==$cmd['stage']) {
            return '対象の児童と工程を確認してください。';
        }
        $date=self::DATES[$step]??null;
        $expected=match ($step) {
            'household'=>['wait'],
            'finalize'=>['yes',preg_match('/上限|世帯|きょうだい|兄弟|姉妹/u',$cmd['values'][1]??'') ? $cmd['values'][1] : null],
            'send'=>[$date,'11月分.zip'],
            'accept'=>[$date,'accepted'],
            'paid'=>[(string)self::CLAIMS[$child][0],$date],
            'grant'=>[$date,(string)self::CLAIMS[$child][1]],
            default=>$date ? [$date] : [],
        };
        if ($cmd['values']!==$expected) return match ($step) {
            'household'=>'管理結果が届いていない世帯です。回答待ちを選びます。',
            'finalize'=>'共通の未確認事項と、きょうだいの保留理由を確認してください。',
            'send'=>'送信控えの日付とZIPの利用月を照合してください。',
            'accept'=>'この児童の受付日と判定を受付通知と照合してください。',
            'grant','paid'=>'児童ごとに入金日と金額を照合してください。',
            default=>'日付と資料を照合してください。',
        };
        $run['done'][$id]=true;
        if (!self::available($run['done'])) $run['finished']=$run['completed']=true;
        $runs[self::KEY]=$run;
        return null;
    }

    public static function view(array $run): array
    {
        $done=$run['done'];
        $actions=[];
        foreach (self::available($done) as $id=>$stage) {
            [$step,$child]=array_pad(explode('.',$id),2,'group');
            $title=$step==='household'?'世帯を確認する':BillingGuide::text(self::LABELS[$step]);
            $submit=$step==='finalize'?BillingGuide::text('ui_c8fc413e1f'):$title;
            $date=self::DATES[$step]??null;
            $actions[]=compact('step','child','stage','title','submit','date');
        }
        $held=isset($done['finalize']);
        $flow=BillingFlow::stages(self::rows($done),null);
        foreach ($flow as &$stage) {
            $stage['alerts']=(int)($stage['key']==='cap' && isset($done['calc']));
        }
        unset($stage);
        return ['key'=>self::KEY,'period'=>self::MONTH,'claims'=>self::CLAIMS,'finished'=>$run['finished'],
            'steps'=>array_keys($done),'actions'=>$actions,'flow'=>$flow,'held'=>$held];
    }

    /** Feed fictional rows to the same progress and scope calculation as the working board. */
    private static function rows(array $done): array
    {
        $rows=[];
        foreach (['a','b','c','d'] as $id) {
            $sibling=!isset(self::CLAIMS[$id]);
            $submitted=!$sibling && isset($done['send']);
            $state=match (true) {
                !isset($done['close'])=>'actual',
                !isset($done['calc'])=>'uncalculated',
                $sibling=>'cap_wait',
                !isset($done['finalize'])=>'ready',
                !$submitted=>'prepared',
                !isset($done['invoice'])=>'submitted',
                !isset($done['deliver'])=>'invoice',
                !isset($done["paid.$id"])=>'unpaid',
                !isset($done["grant.$id"])=>'grant_wait',
                !isset($done['notify'])=>'proxy',
                default=>'complete',
            };
            $row=[
                'child_id'=>$id, 'state'=>$state, 'progress'=>$state,
                'actual'=>['done'=>isset($done['close']),'issues'=>[]],
                'calculated'=>isset($done['calc']), 'reduction_unready'=>false,
                'household_pending'=>$sibling, 'role'=>['role'=>'none'], 'tasks'=>[],
                'on_hold'=>$sibling && isset($done['finalize']),
                'finalized'=>!$sibling && isset($done['finalize']), 'submitted'=>$submitted,
                'acceptance'=>['needed'=>$submitted && !isset($done["accept.$id"])],
                'returned'=>false,'correction'=>false,
                'invoice_id'=>isset($done['invoice'])?$id:null, 'invoice_delivered'=>isset($done['deliver']),
                'guardian_received'=>isset($done["paid.$id"]), 'overpayment'=>null,
                'grant_ready'=>isset($done["grant.$id"]), 'proxy_delivered'=>isset($done['notify']),
            ];
            $row['flow_stage']=BillingFlow::rowStage($row);
            $rows[]=$row;
        }
        return $rows;
    }
}
