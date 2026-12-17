<?php

namespace App\Services\Billing\Practice;

use App\Services\Billing\{BillingGuide, BillingPractice};

/**
 * Scripted cases only. No database records, rate tables or executable destinations.
 * The evidence is fictional. The server evaluates inputs independently from the displayed hints.
 */
final class Courses
{
    // Lesson => [learning goal, ordered operations, optional new title]
    public const PLAN = [
        'basics' => ['原簿と登録内容を照合し、実績を締めて請求を計算してください。', ['close','calculate']],
        'attendance' => ['出欠と時刻の不足だけを直し、全日を確認して実績を締めてください。', ['attendance','arrival','departure','close'], '出欠・来所・退所の修正'],
        'certificate_renewal' => ['以前の証を残して新しい期間を登録し、請求を計算してください。', ['renew','calculate']],
        'quantity' => ['支給量の超過が表示された原因を調べ、正しい条件で計算してください。', ['limit','calculate']],
        'cap_other' => ['管理先に一覧表を渡し、届いた結果から自事業所の負担額を反映してください。', ['send_list','allocation']],
        'cap_self' => ['他事業所の一覧表を受け取り、管理結果を返すまでを記録してください。', ['receive','cap_result']],
        'submission' => ['提出対象を確認し、確定から送信控えの記録まで進めてください。', ['review','prepare','sent'], '確定・提出'],
        'guardian' => ['保護者への請求書の作成から配布、入金の記録まで進めてください。', ['invoice','deliver','paid'], '保護者への請求と入金'],
        'grant' => ['支払通知と照合し、国保連からの入金を記録してください。', ['grant'], '国保連の入金'],
        'proxy' => ['入金後の代理受領通知を確認し、配布を記録してください。', ['proxy'], '代理受領通知'],
        'late' => ['元の利用月の保留を解いて、送信の記録まで進めてください。', ['release','close','calculate','review','prepare','sent']],
        'rejected' => ['通知から元の請求を特定し、訂正・再請求後の受付まで確認してください。', ['reject','repair','resend','receipt']],
        'claim' => ['支払決定後の誤りについて、過誤申立の提出と結果を確認してください。', ['claim','claim_result'], '過誤申立て'],
        'guardian_correction' => ['入金後の請求を訂正し、案内と返金を記録して精算してください。', ['correct','notify','refund','balance']],
        'ordinary' => ['一か月分の請求を実績確認から代理受領通知まで進めてください。', ['close','calculate','review','prepare','sent','receipt','invoice','deliver','paid','grant','proxy']],
    ];

    public const GROUPS = [
        '基礎'=>['basics','attendance'],
        '通常業務'=>['submission','guardian','grant','proxy'],
        '例外対応'=>['certificate_renewal','quantity','cap_other','cap_self','late','rejected','claim','guardian_correction'],
        '総合演習'=>['ordinary'],
    ];

    public static function catalog(): array
    {
        $old = BillingPractice::scenarios();
        $list = [];
        foreach (self::GROUPS as $group=>$courses) {
            foreach ($courses as $key) {
                $goal = self::PLAN[$key][0];
                $list[$key] = [
                    'group'=>$group,
                    'title' => $old[$key]['title'] ?? self::PLAN[$key][2],
                    'goal' => $goal, 'month' => $key === 'late' ? '2026-06' : '2026-07',
                ];
            }
        }
        return $list;
    }

    /** Every document and amount is fictional. No claim calculator, model, URL or file. */
    public static function activity(string $key, int $index, bool $alternate=false): array
    {
        $id = self::PLAN[$key][1][$index];
        $month = $key==='late' ? '2026-06' : '2026-07';
        $next = $key==='late' ? '2026-07' : '2026-08';
        $t = fn($code)=>BillingGuide::text($code);
        $date = fn($day,$label=null)=>[$label ?? $t('ui_6094242aa7'),'date',$day];
        $money = fn($amount)=>number_format($amount).'円';
        $amount = fn($label,$yen)=>[$label,'number',(string)$yen];
        $receipt = [$t('ui_9766adaa62'),$t('ui_f3b0ce0afe')];
        $confirm = [$t('correction_confirm'),'checkbox','yes'];
        $share = $alternate ? 1200 : 1000;
        $public = $share*9;
        $total = $share*10;
        $paid = $key==='guardian' ? ($alternate ? 400 : 200) : 0;
        $newShare = $alternate ? 800 : 700;
        $refund = $share-$newShare;
        $number = $alternate ? '0000000246' : '0000000123';
        $previous = $alternate ? '0000000264' : '0000000132';
        $arrival = $alternate?'14:45':'14:30';
        $start = $alternate?'14:00':'14:15';
        $end = $alternate?'17:40':'17:15';
        $count = $alternate?'9':'8';
        $from = $alternate?'2026-06-25':'2026-07-01';
        $until = $alternate?'2027-05-31':'2027-06-30';
        $allocation = $alternate?450:600;
        $otherTotal = $alternate?25000:30000;
        $zip = $alternate?'L-02.zip':'L-01.zip';
        $day = fn($date)=>$alternate ? date('Y-m-d',strtotime($date.' +1 day')) : $date;
        [$firstDay,$secondDay,$thirdDay] = $alternate ? ['7/8','7/9','7/10'] : ['7/3','7/6','7/7'];
        $ledger = $key==='attendance'
            ? [[$firstDay,'出席',$arrival,'17:00'],[$secondDay,'出席',$start,'17:30'],[$thirdDay,'出席','15:00',$end]]
            : [[$day($month.'-03'),'出席','15:00','17:00'],[$day($month.'-04'),'出席','15:00','17:00']];
        $unit = $alternate?600:500;
        $basis = $key==='quantity'
            ? ['利用実績','6日','合計 '.number_format($share).' 単位']
            : ['利用実績','2日 × '.$unit.' 単位',number_format($share).' 単位'];
        $days = $key==='quantity' ? '6日' : '2日';
        $basisRows = [
            '利用月'=>$month, '利用実績'=>$basis[1], '上限管理'=>'対象外',
            '利用日数'=>'締め済み '.$days, '単位数'=>$key==='quantity' ? $basis[2] : $basis[1],
            '加算・減算'=>'なし', '単位単価'=>'教材の設定 10円',
            '総費用額'=>number_format($share).' 単位 × 10円',
            '保護者負担'=>'事例の負担条件 '.$money($share),
            '国保連請求'=>$money($total).' − '.$money($share),
        ];
        $breakdown = [['利用日数','締め済み',$days],['単位数',$basis[1],$basis[2]],['加算・減算','なし','0 単位'],['単位単価','教材用の仮定','10円'],['総費用額',number_format($share).' 単位 × 10円',$money($total)],
            ['保護者負担','この事例の負担額',$money($share)],['国保連請求','総費用額 − 保護者負担',$money($public)]];
        $statement = ['請求明細書',['項目','内訳','金額・単位'],$breakdown];
        $journal = fn($title,$rows)=>[$title,['項目','記載内容'],$rows];
        $record = fn($title,$paper,$when,$method)=>[$title,['書類','日付','処理'],[[$paper,$when,$method]]];
        $distribution = fn($base)=>[$date($day($base)),[$t('ui_efe684d797'),'optional','']];
        $sourceDate = $day('2026-09-16');
        $issue = in_array($id,['attendance','arrival','departure','renew','limit','repair','correct','reject'],true);
        // The displayed record, reference document and editable fields are separate.
        [$stage,$column,$button,$paper,$current,$fields,$result,$reason] = match ($id) {
            'attendance' => [1,0,"{$firstDay} 出欠未登録",['出欠原簿',['利用日','出欠','来所','退所'],$ledger],
                "{$firstDay}　送迎予定あり ／ 出欠・来所・退所は未登録",[
                    ['原簿で確認した出欠',['出席','欠席','取消'],'出席'],['来所','time',$arrival],['退所','time','17:00']],
                "{$firstDay} 出席 {$arrival}〜17:00",'送迎予定だけで出欠を決めず、同じ日の原簿で両時刻も照合します。'],
            'arrival' => [1,1,"{$secondDay} 来所未入力",['出欠原簿',['利用日','出欠','来所','退所'],$ledger],
                "{$secondDay}　出席 ／ 来所なし ／ 退所 17:30",[['来所','time',$start]],"{$secondDay} 来所 {$start}",'来所は利用開始の時刻です。登録済みの退所は変更しません。'],
            'departure' => [1,2,"{$thirdDay} 退所未入力",['出欠原簿',['利用日','出欠','来所','退所'],$ledger],
                "{$thirdDay}　出席 ／ 来所 15:00 ／ 退所なし",[['退所','time',$end]],"{$thirdDay} 退所 {$end}",'利用終了時刻を照合します。来所の値は保持します。'],
            'close' => [1,5,$t('ui_0e066a6038'),['出欠原簿',['利用日','出欠','来所','退所'],$ledger],
                implode('　／　',array_map(fn($r)=>implode(' ',$r),$ledger)),[],'実績締め済み','この児童の実績を計算の基準として固定します。請求額はまだ確定しません。'],
            'calculate' => [2,3,$t('ui_36621d7431'),$journal('算定条件表',[
                ['利用月',$month],['利用実績',$basis[1]],['加算・減算','なし'],['上限管理','対象外']]),
                '締め済み ／ 未計算',[],'計算済み '.$money($total),'締めた実績から明細ができます。確定・提出は別の操作です。'],
            'renew' => [2,2,'受給者証を追加',$journal('通所受給者証　更新分',[['証番号',$number],['有効開始日',$from],['有効終了日',$until]]),
                '前証の期限 '.($alternate?'2026-06-24':'2026-06-30').' ／ 更新分なし',
                [$date($from,'有効開始日'),$date($until,'有効終了日')],'新証を追加・旧証を保持','更新分の期間を原本の両端と照合します。前証を過去の請求に残します。'],
            'limit' => [2,2,'支給量を修正',$journal('通所受給者証',[['証番号',$number],['支給量',$count.'日／月'],['有効期限','2027-06-30']]),
                '月あたり5回 ／ 実績6日',[['月あたり支給量（回）','number',$count]],"支給量{$count}回・出席6日を保持",'実績を削らず、原本と登録の差を確認します。'],
            'send_list' => [3,2,$t('ui_6e6d3c55cc'),$record('送付台帳','利用者負担額一覧表',$day('2026-08-02'),'星の家宛'),
                '管理事業所　星の家 ／ 未送付',[$date($day('2026-08-02'),$t('ui_9fa9c7fbe5'))],'一覧表送付済み','管理事業所への送付日を控えで確認します。'],
            'allocation' => [3,2,$t('ui_9e3db9bf02'),['利用者負担上限額管理結果票',['管理区分','事業所','管理後負担額'],[
                ['3　調整あり','星の家',$money(4600-$allocation)],['','青空教室',$money($allocation)],['受領日',$day('2026-08-05'),'合計 4,600円']]],
                '管理先　星の家 ／ 管理結果は未反映',[$amount($t('ui_510811cc85'),$allocation),
                    [$t('ui_63cbb3ffcd'),[$t('ui_252bed2c00'),$t('ui_a8b725203c'),$t('ui_a98e118045')],$t('ui_a98e118045')],
                    $date($day('2026-08-05'),$t('ui_9fa9c7fbe5'))],'管理後負担額'.$money($allocation),'結果票の自事業所の行と区分を照合します。月の上限額とは異なります。'],
            'receive' => [3,1,$t('ui_5c96af6c8a'),['利用者負担額一覧表',['事業所','総費用額','利用者負担額'],[
                ['星の家',$money($otherTotal),'0円'],['受領印',$day('2026-08-02'),'']]],
                '自事業所で管理 ／ 星の家は未受領',[$amount($t('ui_e3c5aa986a'),$otherTotal),$amount($t('ui_dd71081d80'),0),
                    $date($day('2026-08-02'),$t('ui_9fa9c7fbe5'))],'一覧表受領・負担額0円','負担額が0円でも受領の記録が必要です。'],
            'cap_result' => [3,2,$t('ui_8fe590a8fc'),$record('送付台帳','管理結果票',$day('2026-08-04'),'星の家宛'),
                '青空教室 '.$money($share).' ／ 星の家 0円 ／ 送付記録なし',[$date($day('2026-08-04'),$t('ui_9fa9c7fbe5'))],
                '管理結果票送付済み','受領した一覧表と、自事業所から送った結果票を区別します。'],
            'review' => [4,0,'総合チェック',$statement,'実績・受給者証　登録あり ／ 総費用額 '.$money($total).' ／ 給付 '.$money($public).' ／ 負担 '.$money($share),
                [],'総合チェック確認済み','給付分と負担分の合計を照合します。まだ提出データは作成されません。'],
            'prepare' => [4,1,$t('ui_e540762a27'),$statement,'提出対象 1名 ／ 総合チェック済み ／ 未確定',[],
                '練習用提出控えを作成','対象児童の請求が確定します。ZIP作成と送信は別の手続きです。'],
            'sent' => [4,2,$t('ui_2980656b4d'),['電子請求　送信控え',['処理','日付','送信ファイル'],[
                ['作成',$next.'-05',$zip],['送信',$day($next.'-06'),$zip]]],'確定済み ／ 送信記録なし',
                [$date($day($next.'-06')),[$t('ui_f9644a4437'),['L-01.zip','L-02.zip'],$zip]],'送信記録あり','控えのファイル名と送信日を照合します。受付結果はまだ未確認です。'],
            'receipt','reject' => [5,1,$t('ui_96a219cb09'),['受付点検結果票',['受付日','判定','内容'],[
                $id==='reject'?[$day('2026-08-06'),'エラー','受給者証番号の相違']:[$day('2026-08-08'),'受付完了','エラーなし']]],
                ($key==='rejected'&&$id==='receipt'?'再請求済み':'送信済み').' ／ 結果未登録',
                [$date($day($id==='reject'?'2026-08-06':'2026-08-08')),[$t('ui_222d77f2dd'),$receipt,$receipt[(int)($id==='reject')]]],
                $id==='reject'?'受付エラー・証番号相違':'受付完了','結果票の受付日と判定を照合します。送信だけでは受付完了になりません。'],
            'invoice' => [6,1,$t('ui_3b52a58d91'),$statement,'受付完了 ／ 保護者負担 '.$money($share).' ／ 未発行',[],
                '練習用請求書 '.$money($share),'保護者負担分の請求書を作ります。まだ配布されません。'],
            'deliver' => [6,2,$t('ui_bf338987d4'),$record('配布台帳','請求書　'.$money($share),$day('2026-08-10'),'手渡し'),
                '8/9 発行 ／ 配布記録なし',$distribution('2026-08-10'),'請求書配布済み','発行日と配布日は異なります。台帳で配布日を確認します。'],
            'paid' => [7,1,'入金を記録',['入金台帳',['入金日','内訳','入金額'],[
                ['8/15','前回まで',$money($paid)],[$day('2026-08-20'),'今回',$money($share-$paid)]]],
                '保護者請求 '.$money($share).' ／ 登録済み '.$money($paid),
                [$amount('入金額（累計・円）',$share),$date($day('2026-08-20'),'入金日')],'保護者入金 累計'.$money($share),'前回分と今回分を合わせた累計です。給付分は含みません。'],
            'grant' => [8,2,$t('ui_d5f282a925'),$journal('国保連　支払通知書',[['支払日',$day('2026-09-15')],['児童別給付額',$money($public)],['調整','なし']]),
                '国保連請求 '.$money($public).' ／ 保護者入金 '.$money($share),
                [$date($day('2026-09-15')),$amount($t('ui_9957120c6d'),$public)],'国保連入金 '.$money($public),'支払通知の給付分だけを照合します。入金後に通知書の配布へ進めます。'],
            'proxy' => [9,2,$t('ui_3338004dc9'),['代理受領通知　配布台帳',['処理','日付','内容'],[
                ['入金',$day('2026-09-15'),$money($public)],['配布',$sourceDate,'手渡し']]],
                '通知額 '.$money($public).' ／ 未配布',$distribution('2026-09-16'),'代理受領通知配布済み','入金日と配布日を区別し、通知を渡した日を記録します。'],
            'release' => [1,5,$t('ui_f91f57b1c2'),$journal('月遅れ管理簿',[['利用月',$month],['保留理由','原本未着'],['確認日',$day('2026-07-02').' 原本受領・照合済み']]),
                '受給者証の確認待ちで保留中',[],'6月分の保留を解除','保留理由が解消した月に戻り、元の利用月の実績を使います。'],
            'repair' => [5,2,'受給者証を修正',$journal('通所受給者証',[['証番号',$number],['有効期限','2027-06-30']]),
                '返戻対象の登録番号 '.$previous,[['受給者証番号','text',$number,$previous]],'証番号を訂正 '.$number,'先頭の0を含め、返戻対象の番号と原本を一桁ずつ照合します。'],
            'resend' => [5,2,'再請求を記録',$record('再提出控え','再請求分',$day('2026-08-07'),'送信済み'),
                '証番号訂正済み ／ 再請求準備中',[$date($day('2026-08-07'),'実際の再請求日')],'再請求済み・結果待ち','再提出の控えを確認します。受付の判定は結果票で確認します。'],
            'claim' => [5,3,'過誤申立の提出を記録',$journal('過誤申立　提出控え',[['申立理由','支払決定後の重複'],['提出日',$day('2026-09-20')],['控え番号',$alternate?'K-82':'K-57']]),
                '支払決定済み ／ 申立データ出力済み',[$date($day('2026-09-20'),'提出日'),['提出控え','text',$alternate?'K-82':'K-57']],
                '過誤申立済み・結果待ち','申立データ出力と実際の提出は別です。控えの日付と番号を確認します。'],
            'claim_result' => [5,3,'結果通知を開く',$journal('過誤申立結果通知書',[['控え番号',$alternate?'K-82':'K-57'],['通知日',$day('2026-10-15')],['結果','承認']]),
                '提出記録 '.($alternate?'K-82':'K-57').' ／ '.$day('2026-09-20'),[],'結果通知の記載は承認','提出控えと結果通知の番号を照合します。ここでは通知の読み取りだけを練習します。'],
            'correct','notify','refund','balance' => [7,2,match($id){
                'correct'=>'訂正内容を記録して始める','notify'=>'保護者への案内を記録','refund'=>'返金を記録',default=>'照合して訂正完了を記録'},
                $journal('保護者請求　訂正台帳',array_slice([
                    ['訂正理由','利用実績の訂正'],['入金済み',$money($share)],['訂正後',$money($newShare)],
                    ['案内日',$day('2026-09-02')],['返金日',$day('2026-09-05')],['返金額',$money($refund)]],
                    0,match($id){'correct'=>3,'notify'=>4,default=>6})),
                '訂正前 '.$money($share).' ／ 訂正後 '.$money($newShare).' ／ 未精算 '.($id==='balance'?'0円':$money($refund)),
                match($id){
                    'correct'=>[['訂正の理由（必須）','reason','利用実績の訂正'],$confirm],
                    'notify'=>[$date($day('2026-09-02')),$confirm],
                    'refund'=>[$date($day('2026-09-05')),$amount($t('correction_cash_amount'),$refund),$confirm],
                    default=>[$confirm]},
                match($id){'correct'=>'訂正後'.$money($newShare),'notify'=>'保護者へ案内済み','refund'=>'返金'.$money($refund),default=>'精算済み・差額0円'},
                '訂正理由と実際の案内・返金を順に照合します。元の入金は残し、差額だけを精算します。'],
        };

        $initial = match ($stage) {
            1 => match ($id) {
                'release'=>['確認済み','記録あり','記録あり','照合済み','確認済み','保留中'],
                'attendance'=>['未登録','未登録','未登録','予定あり','確認待ち','未締め'],
                'arrival'=>['出席','未入力','17:30','照合済み','確認待ち','未締め'],
                'departure'=>['出席','15:00','未入力','照合済み','確認待ち','未締め'],
                default=>['出席'.count($ledger).'日','記録済み','記録済み','照合済み','確認済み','未締め']},
            2=>['締め済み','確認済み','照合済み','未計算'],
            3=>$key==='cap_self'?['青空教室','受領待ち','未送付']:['星の家','一覧表を照合','未反映'],
            4=>['未確認','未確定','未送信'],
            5=>$key==='claim'?['送信済み','支払決定済み','対象なし','未申立']:['送信済み','確認待ち','対象なし','対象なし'],
            6=>['受付完了','未作成','未配布'],
            7=>[$money($share),$money($key==='guardian_correction' ? $share : $paid),'対象なし'],
            8=>[$money($public),'未照合','未記録'],
            9=>['入金済み','練習用通知書','未配布'],
        };
        $after = match($id) {
            'attendance'=>[0=>'出席',1=>$arrival,2=>'17:00'],
            'arrival'=>[1=>$start], 'departure'=>[2=>$end],
            'grant'=>[1=>$money($public),2=>'入金済み'],
            'reject'=>[1=>'受付エラー',2=>'訂正待ち'],
            default=>[$column=>$result],
        };
        if ($id==='receipt' && $key==='rejected') {
            $after[2] = '再請求分を受付';
        }
        $submit = match($id) {
            'prepare'=>$t('ui_c8fc413e1f'), 'review'=>'確認を終える', 'claim_result'=>'通知を確認',
            'attendance','arrival','departure','renew','limit','repair'=>'保存する',
            default=>$button,
        };
        return compact('id','stage','column','button','submit','paper','current','fields','result','reason','issue','initial','after','statement','basisRows');
    }
}
