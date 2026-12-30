<?php

namespace App\Services\Billing\Practice;

use App\Services\Billing\BillingGuide;

/** Fictional event log. Only action keys are saved, never field values or business identifiers. */
final class PracticeOffice
{
    public const GROUPS = [BoardMonth::KEY=>'請求ボード','month_team'=>'通常業務', 'mixed_team'=>'総合演習'];
    private const PEOPLE = ['青木 そら','白井 ひなた','森 なぎ','川上 あお','岡 かえで','石野 ゆう','林 れん','谷 いと'];
    private const DATES = ['8月5日','8月6日','8月8日','9月1日','9月15日','9月16日'];
    // Each row in the office can progress independently. Deposits are two separate branches.
    private const ACTIONS = [
        'time'=>[1,'退所を補う','7月7日の退所時刻','time'],
        'close'=>[1,'実績を締める'],
        'renew'=>[2,'更新証を追加','有効開始日','date'],
        'hold'=>[2,'支給量の確認を依頼して保留'],
        'days'=>[2,'算定対象日を訂正','原簿にない日','date'],
        'calc'=>[2,'請求を計算'],
        'track'=>[3,'管理先の回答待ちにする'],
        'cap'=>[3,'管理結果を反映','青空教室の管理後負担額（円）','number'],
        'inspect'=>[4,'明細を確認','明細の利用日数','number'],
        'finalize'=>[4,'請求を確定'],
        'file'=>[4,'請求ファイルを作成'],
        'send'=>[4,'送信を記録','送信したファイル名','text'],
        'accept'=>[5,'受付を記録','受付日','date'],
        'back'=>[5,'返戻を登録','返戻通知の整理番号','text'],
        'fix'=>[2,'証番号を訂正','原本の証番号','text'],
        'recalc'=>[2,'再計算'],
        'recheck'=>[4,'再請求分を照合','明細の利用日数','number'],
        'refinal'=>[4,'再請求を確定してZIPを作る'],
        'refile'=>[4,'再提出ファイルを作成'],
        'resend'=>[4,'再送を記録','再送したファイル名','text'],
        'again'=>[5,'再受付を記録','再受付日','date'],
        'invoice'=>[6,'利用料請求書を作成'],
        'deliver'=>[6,'請求書の配布を記録','配布日','date'],
        'paid'=>[7,'保護者入金を記録','累計入金（円）','number'],
        'grant'=>[8,'国保連入金を記録','児童別給付額（円）','number'],
        'notify'=>[9,'通知書の配布を記録','配布日','date'],
    ];

    public static function catalog(array $runs): array
    {
        $items=[];
        foreach (self::GROUPS as $key=>$group) {
            $run=$runs[$key]??[];
            if ($key===BoardMonth::KEY) {
                $items[$key]=['group'=>$group,'month'=>BoardMonth::MONTH,'title'=>'請求ボードで1か月を練習',
                    'goal'=>'4名の実績を締め、きょうだい2名を保留。残る2名の通知まで進めます。',
                    'completed'=>$run['completed']??false,'active'=>isset($run['done']) && !$run['finished']];
                continue;
            }
            $mixed=$key==='mixed_team';
            $items[$key]=[
                'group'=>$group, 'month'=>'2026-07',
                'title'=>$mixed?'事業所の請求担当　8人':'一か月を担当　2人',
                'goal'=>$mixed?'請求できる分を進め、返戻と保留の引継ぎまで行う':'実績から入金と通知まで、2人分を担当する',
                'completed'=>$run['completed']??false, 'active'=>isset($run['day']),
            ];
        }
        return $items;
    }

    private static function rows(string $key,array $run): array
    {
        $mixed=$key==='mixed_team';
        $day=$run['day'];
        $rows=[];
        foreach (array_slice(self::PEOPLE,0,$mixed?8:2) as $i=>$name) {
            $id='p'.($i+1);
            $done=$run['log'][$id]??[];
            $has=static fn($action)=>in_array($action,$done,true);
            $type=$mixed?(['time','renew','cap','limit','return'][$i]??'clean'):($i===1?'days':'basic');
            $total=$i%2?12000:10000;
            $unit=$i%2?600:500;
            $share=$type==='cap'?600:intdiv($total,10);
            $grant=$total-$share;
            $paper=['出欠原簿'=>'7/3・7/7　出席 15:00〜17:00','予約・送迎／保護者確認'=>'担当者が照合・確認済み'];
            $before=match($type) {
                'time'=>['time','close','calc'],
                'renew'=>['renew','calc'],
                'cap'=>['track','cap'],
                'limit'=>['hold'],
                'basic'=>['close','calc'],
                'days'=>['close','calc','days','recalc'],
                default=>[],
            };
            $status=match($type){
                'time'=>$has('time')?'7/7 退所 17:00':'7/7 退所 —',
                'renew'=>$has('renew')?'新証 7/1から':'旧証 6/30まで',
                'cap'=>$has('cap')?'管理後 600円':'一覧表送付済み',
                'limit'=>'支給量5日・利用6日',
                'basic','days'=>'出席2日',
                default=>'計算済み',
            };
            if ($type!=='time' && $type!=='limit') $paper['登録実績']='7/3・7/7　出席 15:00〜17:00';
            if ($type==='renew') $paper['更新証　旧証は保存']='2026-07-01 〜 2027-06-30 ／ 支給量・上限に変更なし';
            if ($type==='time') $paper['登録済み実績']='7/3 両時刻あり ／ 7/7 来所 15:00　退所 '.($has('time')?'17:00':'—');
            if ($type==='limit') {
                $paper=['出欠原簿・登録'=>'7/1・2・3・6・7・8　全日出席','受給者証と登録'=>'ともに月5日。追加決定の連絡なし'];
            }
            if ($type==='cap') {
                $paper['星の家（管理先）']='8/2 利用者負担額一覧表を送付';
                $paper['利用者負担上限額管理結果票']=$day<1?'未着':'8/6 星の家 4,000円 ／ 青空教室 600円';
            }
            $path=$type==='limit'?$before:[...$before,'inspect','finalize','file','send','accept'];
            if ($type==='return') {
                array_push($path,'back','fix','recalc','recheck','refinal','refile','resend','again');
            }
            $pending=array_values(array_diff($path,$done));
            $next=$pending[0]??null;
            $ready=[];
            $wait='';
            $stage=self::ACTIONS[$next][0]??5;
            $wrong=$type==='days'&&!$has('recalc');
            if ($has('close')) $status='実績締め済み';
            if (!in_array($type,['time','basic','days','limit'],true)) $paper['実績締め']='開始前に締め済み';
            if ($type==='days'&&$has('calc')&&!$has('recalc')) {
                $paper['算定対象の登録']=$has('days')?'7/3・7/7':'7/3・7/4・7/7';
            }
            if (($has('calc')||in_array($type,['cap','clean','return'],true))) {
                $status=$wrong?($has('days')?'訂正済み・再計算前':'明細 3日'):'計算済み';
                $paper['請求明細書']=$wrong?'算定日 7/3・7/4・7/7　3日分':"2日 × {$unit}単位 ／ ".number_format($total).'円';
                if (!$wrong && ($type!=='cap'||$has('cap'))) $paper['請求内訳']="負担 {$share}円 ／ 給付 {$grant}円";
            }
            if ($has('track')&&!$has('cap')) $status=$day<1?'星の家に照会中':'管理結果票が到着';
            foreach (['inspect'=>'明細確認済み','finalize'=>'確定済み','file'=>'ZIP作成済み・送信前','send'=>'送信記録あり','accept'=>'受付済み',
                'back'=>'返戻・証番号相違','fix'=>'証番号訂正済み','recheck'=>'再照合済み','refinal'=>'再確定済み','refile'=>'再提出用ZIP作成済み・送信前',
                'resend'=>'再送信記録あり','again'=>'再受付済み','hold'=>'保留中・自治体に支給量を照会'] as $action=>$text) {
                if ($has($action)) $status=$text;
            }
            if ($has('back')&&$has('recalc')&&!$has('recheck')) $status='再計算済み';
            if ($has('file')&&$day>=1) $paper['電子請求 送信控え']="8/6 送信　J-{$id}.zip";
            if ($has('send')&&$day>=2) $paper['受付点検結果票']='2026-08-08 受付完了';
            if ($type==='return'&&$has('accept')&&$day>=3) {
                $paper['審査結果　返戻通知']='9/1　整理番号 R-05 ／ 証番号相違';
                $paper['通所受給者証']='原本 0000000156 ／ 登録 '.($has('fix')?'0000000156':'0000000165');
                if ($has('refile')&&$day>=4) $paper['再提出控え']='9/2 送信　R-p5.zip';
                if ($has('resend')&&$day>=4) $paper['再受付結果票']='2026-09-15 受付完了';
            }
            if ($next!==null) {
                $gate=['cap'=>1,'send'=>1,'accept'=>2,'back'=>3,'resend'=>4,'again'=>4][$next]??0;
                if ($day<$gate) {
                    $wait=['cap'=>'管理結果待ち','send'=>'送信控え待ち','accept'=>'受付結果待ち','back'=>'審査結果待ち','resend'=>'再送控え待ち'][$next]??'再受付待ち';
                } else $ready[]=$next;
            } elseif (!$mixed) {
                if ($has('invoice')) $paper['利用料請求書']="ご請求額 {$share}円".($day>=3?' ／ 配布台帳 2026-08-10':'');
                if ($day>=3) $paper['入金台帳']="8/20　保護者 {$share}円";
                if ($day>=4) $paper['国保連支払通知']="9/15　給付 {$grant}円";
                if ($has('grant')&&$day>=5) $paper['法定代理受領額通知書']="代理受領額 {$grant}円 ／ 配布台帳 2026-09-16";
                $status=($has('paid')?'保護者入金済み':($has('deliver')?'配布済み':($has('invoice')?'請求書作成済み':'受付済み')))
                    .' ／ '.($has('notify')?'通知済み':($has('grant')?'給付入金済み':'給付未記録'));
                if (!$has('invoice')) $ready[]='invoice';
                elseif (!$has('deliver')&&$day>=3) $ready[]='deliver';
                elseif ($has('deliver')&&!$has('paid')&&$day>=3) $ready[]='paid';
                if ($day>=4&&!$has('grant')) $ready[]='grant';
                if ($day>=5&&$has('grant')&&!$has('notify')) $ready[]='notify';
                if (!$ready&&(!$has('paid')||!$has('notify'))) $wait=$day<3?'配布台帳待ち':($day<4?'支払通知待ち':'通知の配布待ち');
                $stage=self::ACTIONS[$ready[0]??''][0]??($has('grant')?9:($day<3?6:8));
            }
            if ($mixed&&$has('accept')&&$day<3) $wait='審査結果待ち';
            if ($mixed&&$has('accept')&&$day>=3&&$type!=='return') $status='支払決定済み';
            $choices=match($stage){
                1=>['time','close'],2=>['renew','days','fix',$has('calc')||$has('back')?'recalc':'calc','hold'],
                3=>['track','cap','finalize'],
                4=>$has('back')?['recheck','refinal','refile','resend']:['inspect','finalize','file','send'],
                5=>['accept','back','again'],
                default=>['invoice','deliver','paid','grant','notify'],
            };
            $choices=array_values(array_diff($choices,$done));
            if (!$has('finalize')) $choices=array_diff($choices,['file']);
            if (!$has('refinal')) $choices=array_diff($choices,['refile']);
            $choices=array_values($choices);
            if ($wait) $choices=[];
            $settled=!$ready && !$wait;
            $held=$has('hold');
            if ($held) $stage=2;
            if ($type==='return'&&$has('accept')&&$day>=3&&!$has('back')) $status='審査結果あり';
            if ($day>=3&&$has('accept')&&$type!=='return') $paper['審査結果']='9/1 支払決定';
            $rows[]=compact('id','name','status','stage','wait','paper','done','settled','held','ready')+[
                'actions'=>$settled?[]:$choices,
                'answers'=>['time'=>'17:00','renew'=>'2026-07-01','days'=>'2026-07-04','cap'=>'600',
                    'inspect'=>'2','recheck'=>'2','send'=>"J-{$id}.zip",'accept'=>'2026-08-08','back'=>'R-05','fix'=>'0000000156',
                    'resend'=>'R-p5.zip','again'=>'2026-09-15','deliver'=>'2026-08-10','paid'=>(string)$share,
                    'grant'=>(string)$grant,'notify'=>'2026-09-16'],
            ];
        }
        return $rows;
    }

    private static function canAdvance(array $rows,int $day): bool
    {
        if (!isset(self::DATES[$day+1])) return false;
        $waiting=false;
        foreach ($rows as $row) {
            if ($row['wait']) $waiting=true;
            if ($row['ready'] && !($day>=3 && $row['ready']===['paid'])) return false;
            if ($day>=3 && $row['ready']===['paid']) $waiting=true;
        }
        return $waiting;
    }

    public static function apply(array &$runs,string $key,array $cmd): ?string
    {
        if ($key===BoardMonth::KEY) return BoardMonth::apply($runs,$cmd);
        $run=$runs[$key]??['completed'=>false];
        $op=$cmd['op'];
        if ($op==='restart'||($op==='start'&&!isset($run['day']))) {
            $runs[$key]=['day'=>0,'log'=>[],'completed'=>$run['completed']];
            return null;
        }
        if (!isset($run['day'])) return '一覧から担当を開始してください。';
        if ($op==='resume') return null;
        if ($op!=='submit'||$cmd['period']!=='2026-07') return '担当月と操作を確認してください。';
        $rows=self::rows($key,$run);
        $id=$cmd['child'];
        $action=$cmd['step'];
        if ($action==='advance') {
            if ($cmd['stage']!==0||$id!=='office'||$cmd['values']!==[]||!self::canAdvance($rows,$run['day'])) {
                return '未処理の資料と保留先を確認してください。';
            }
            $run['day']++;
        } else {
            $row=array_column($rows,null,'id')[$id]??null;
            if (!$row || !isset(self::ACTIONS[$action]) || $cmd['stage']!==self::ACTIONS[$action][0]) {
                return '対象の児童と工程を確認してください。';
            }
            if (!in_array($action,$row['ready'],true)) {
                if ($row['settled']) return 'この児童は今回の担当範囲を終えています。再処理は不要です。';
                if ($row['wait']) return $row['wait'].'です。届くまで記録できません。';
                return self::hint($row);
            }
            $answers=$row['answers'];
            if ($cmd['values']!==(isset($answers[$action])?[$answers[$action]]:[])) {
                return '資料と入力が一致しません。'.self::hint($row);
            }
            $run['log'][$id][]=$action;
            // Keep both legacy history keys so a run paused between them can still resume.
            if ($action==='finalize') $run['log'][$id][]='file';
            if ($action==='refinal') $run['log'][$id][]='refile';
        }
        if (!in_array(false,array_column(self::rows($key,$run),'settled'),true)) {
            $run['completed']=true;
            $run['lastDay']=$run['day'];
            unset($run['day']);
        }
        $runs[$key]=$run;
        return null;
    }

    private static function hint(array $row): string
    {
        return match($row['ready'][0]??null) {
            'time','close'=>'原簿と全日の登録を見比べ、時刻が欠けていれば締める前に補います。',
            'renew','hold'=>'証の有効期間と支給量を確認します。原本自体の上限を超えたら実績を減らさず照会します。',
            'track','cap'=>'管理先の結果票が届くまで確定できません。届いたら青空教室の行を照合します。',
            'days','calc','recalc','inspect','recheck'=>'原簿の日付と明細の算定日数を照合してください。訂正後には再計算が必要です。',
            'finalize','file','send','refinal','refile','resend'=>'明細を確認してから確定してZIPを作成。送信控えは作成したファイルと照合します。',
            'accept','again','back','fix'=>'受付票と審査の通知を区別し、返戻なら理由と証番号の原本を見直します。',
            default=>'保護者の台帳と国保連の支払通知を区別します。代理受領の通知は給付入金後です。',
        };
    }

    public static function view(string $key,array $run): array
    {
        if ($key===BoardMonth::KEY) return BoardMonth::view($run);
        $finished=!isset($run['day']);
        $day=$run['day']??$run['lastDay'];
        $rows=self::rows($key,$run+['day'=>$day]);
        $canAdvance=self::canAdvance($rows,$day);
        foreach ($rows as &$row) {
            $row['hint']=$row['wait']?:self::hint($row);
            unset($row['ready'],$row['answers']);
        }
        unset($row);
        $actions=self::ACTIONS;
        foreach (BoardMonth::LABELS as $action=>$label) {
            if (isset($actions[$action])) $actions[$action][1]=BillingGuide::text($label);
        }
        return compact('rows','finished','key','canAdvance','actions')+[
            'date'=>self::DATES[$day],
            'event'=>$canAdvance?self::DATES[$day+1]:null,
        ];
    }
}
