<?php

namespace App\Services\Billing\Practice;

/**
 * Fiction only. Values are read from the case documents, never from live models.
 * A run stores only the cursor of each assignment; the public view never includes
 * the private validation keys or a document that has not arrived yet.
 */
final class PracticeDesk
{
    public const TRACKS = [
        'bus_locked'=>[4,'送迎記録と確定済み明細','送電','送迎台帳と作成済みデータを照合する'],
        'bus_sent'=>[4,'送信後に届いた運転日誌','送照撤','受付状況を確認して訂正する'],
        'bus_paid'=>[5,'支払決定後の送迎記録','送再富','自治体の手順に従い給付と負担を精算する'],
        'cap_copy'=>[3,'配布した結果票の照合','国様','配布先と請求への影響を確かめる'],
        'cap_change'=>[3,'管理後に届いた訂正一覧表','国様再','配分変更と各事業所の再請求を追う'],
        'cap_missing'=>[3,'管理台帳と利用契約の照合','国様','全関係先の資料を点検して配分し直す'],
        'overlap'=>[4,'同一日の返戻通知','重審','出欠と事業所間の記録で訂正主体を決める'],
        'absence_overlap'=>[4,'欠席対応と他所の利用','重審','算定記録を突合し原簿を保全する'],
    ];

    public static function catalog(array $runs): array
    {
        $out=[];
        foreach (self::TRACKS as $id=>[$section,$title,$sources,$goal]) {
            $run=$runs[$id]??[];
            $out[$id]=compact('section','title','sources','goal')+[
                'active'=>isset($run['positions']) && empty($run['finished']),
                'completed'=>$run['completed']??false,
            ];
        }
        return $out;
    }

    private static function step(int $stage, string $phase, string $verb, array $fields, string $result,
        string $note, array $papers=[], string $hint='', array $choices=[], string $kind='work'): array
    {
        return compact('stage','phase','verb','fields','result','note','papers','hint','choices','kind');
    }

    private static function waitFor(string $document,int $stage,string $reason): array
    {
        return self::step($stage,'外部回答',$document.'を受け取る',[],$document.'受領',$reason,[],'',[],'wait');
    }

    private static function route(string $state,string $correct,string $result,string $note,array $more=[]): array
    {
        return self::step(4,'請求状態の確認',$correct,[], $result,$note,
            ['請求履歴'=>$state]+$more,'送信履歴、取下げの可否、審査結果を別々に見ます。',
            ['確定を解除','取下げを依頼','過誤を申し立てる','照会して保留']);
    }

    private static function bus(string $key): array
    {
        $paid=$key==='bus_paid';
        $sent=$key==='bus_sent';
        $real=$paid?1:($sent?0:1);
        $old=$paid?0:2;
        $actual=['なし','迎のみ','往復'][$real];
        $total=10000+500*$real;
        $oldTotal=10000+500*$old;
        $fee=intdiv($total,10);
        $oldFee=intdiv($oldTotal,10);
        $benefit=$total-$fee;
        $diff=$benefit-($oldTotal-$oldFee);
        $status=$paid?'支払決定済み・8月処理済み':($sent?'送信済み・受付期間内':'確定済み・ファイル作成済み・未送信');
        $slip=$sent?'運行なし・家族送迎':'迎　学校→青空　／　送り　家族';
        $first=self::step(1,'原簿照合','照合結果を記録',['対象日（日）'=>'7','送迎の片道数'=>(string)$real],
            '7日の送迎を特定','原簿を残し、訂正できる時点を送信履歴で確認します。',[
                '送迎記録'=>"3日　送迎なし\n7日　{$slip}",
                '出欠原簿'=>"3日　出席 15:00〜17:00\n7日　出席 14:45〜17:00",
                'サービス提供実績記録票'=>"3日　送迎0回\n7日　送迎{$old}回",
                '請求明細書'=>"基本10,000円 ＋ 送迎{$old}回 × 500円（教材単価）\n費用{$oldTotal}円　負担{$oldFee}円",
                '処理状況'=>$status,
            ],'本人の出席と事業所による往復の記録を分けます。');
        $steps=[$first];
        if ($paid) {
            $steps[]=self::route($status,'過誤を申し立てる','通常過誤の申立て済み','まだ取下げは確定していません。処理結果を待ちます。',
                ['青葉市からの回答'=>'今回は通常過誤。処理結果確認後に元の利用月で再請求。']);
            $steps[]=self::waitFor('過誤決定通知',5,'通知の控えと元の給付額を照合します。');
            $steps[]=self::step(5,'過誤処理','取下げ額を確認',['取消給付額（円）'=>'9000'],'過誤処理結果確認済み','元の請求を残し、訂正版を作成できます。',['過誤決定通知'=>'対象給付 9,000円　取下げ済み']);
        } elseif ($sent) {
            $steps[]=self::route($status,'取下げを依頼','取下げ依頼中','依頼だけで再送せず、受理を確認します。',['状況照会（模擬）'=>'対象伝送 S7 のみ取下げ可。管理者と照合済み。']);
            $steps[]=self::waitFor('取下げ結果',4,'受付システムの回答を対象伝送と突合します。');
            $steps[]=self::step(4,'取下げ照会','取下げ結果を記録',['受理された伝送番号'=>'S7'],'取下げ受理済み','旧送信分は無効です。元の記録から訂正します。',['取下げ依頼一覧'=>'S7　受理　／　X3　不受理']);
        } else {
            $steps[]=self::route($status,'確定を解除','確定解除済み','作成済みの旧版を送信候補から外します。');
            $steps[]=self::step(4,'旧版管理','旧データを無効化',['版'=>'V1'],'V1は送信不可','旧版の履歴を残して実績を訂正できます。',['作成履歴'=>'V1 未送信']);
        }
        $steps[]=self::step(1,'実績訂正','送迎実績と加算を更新',['迎（有／無）'=>$real?'有':'無','送り（有／無）'=>'無'],'送迎 '.$actual,'利用日と出欠は残しました。算定額に反映します。');
        $steps[]=self::step(2,'再計算','請求を再計算',[],"費用{$total}円　負担{$fee}円",'事業所ごとの負担額と給付額を切り分けます。');
        $steps[]=self::step(2,'差額照合','負担額の変化を確認',['訂正後の負担額（円）'=>(string)$fee,'旧負担との差の絶対額（円）'=>(string)abs($fee-$oldFee)],'負担差額照合済み',
            $sent?'併用先へ訂正連絡し、再配分します。':'単独利用なので上限管理の再配分はありません。',
            ['再計算明細'=>"基本10,000円　送迎{$real}回　費用{$total}円\n給付{$benefit}円　負担{$fee}円",'受給者証'=>$sent?'管理は青空。併用先は星。上限4,600円。':'単独利用・負担上限4,600円']);
        if ($sent) {
            $steps[]=self::step(3,'事業所間調整','訂正を連絡',['宛先'=>'星'],'星へ連絡済み','旧結果票での提出を止めて再計算します。');
            $steps[]=self::step(3,'再配分','上限管理を再計算',[],'合計2,000円','上限内です。各明細の負担額を照合します。',['星の一覧表'=>'負担1,000円']);
            $steps[]=self::step(3,'再配分','訂正結果票を送付',['青空（円）'=>'1000','星（円）'=>'1000'],'訂正版送付済み','星の反映を確認してから提出します。');
            $steps[]=self::waitFor('星の反映確認',3,'両明細の負担額が訂正版に一致しました。');
        }
        return [...$steps,...self::resubmit((string)$benefit,$paid,$diff)];
    }

    private static function resubmit(string $amount,bool $adjust=false,int $diff=0): array
    {
        $s=[
            self::step(4,'再確定','訂正明細を再確定',[],'再確定済み','伝送には確定後の版が必要です。'),
            self::step(4,'再提出','伝送データを再作成',[],'訂正版 V2 作成済み','未送信です。対象版と給付額を確認します。'),
            self::step(4,'再提出','訂正版を模擬送信',['版'=>'V2','給付額（円）'=>$amount],'再請求送信済み','送信控えと処理結果を照会します。',['訂正後の送信候補'=>"V1 無効\nV2 給付{$amount}円"]),
            self::waitFor('審査結果',5,'支払決定の内容を訂正後の請求と照合します。'),
            self::step(5,'審査結果','決定額を照合',['決定額（円）'=>$amount],'訂正版の支払決定確認済み',$adjust?'元の給付と相殺した差額を確認します。':'請求額と決定額が一致しました。入金確認は別に必要です。',['支払決定通知'=>"決定 {$amount}円　未入金"]),
        ];
        if ($adjust) {
            $s[]=self::step(8,'過誤調整','調整差額を記録',['増減（符号付き円）'=>$diff>0?'+'.$diff:(string)$diff],'給付差額調整済み','給付の調整と保護者負担の精算を別に扱います。',['精算内訳'=>"元の給付9,000円　訂正後{$amount}円\n増額は +、減額は - を付ける"]);
            $s[]=self::step(6,'保護者精算','差額を説明して追加請求',['追加請求（円）'=>'50'],'追加請求済み','入金前です。保護者台帳に残高を残します。',['保護者台帳'=>'旧入金1,000円　訂正後負担1,050円　説明内容確認済み']);
        }
        return $s;
    }

    private static function management(string $key): array
    {
        $missing=$key==='cap_missing';
        $changed=$key==='cap_change';
        $r=[];
        $ledger="青空（管理）2,500円　星 1,000円　森 0円";
        if ($missing) {
            $r[]=self::step(3,'利用先照合','利用先を追加',['未登録の事業所'=>'海'],'海を追加・未受領','利用先は揃いました。未受領と転記漏れを区別します。',[
                '受給者証・契約欄'=>'管理は青空、併用は星・森・海。上限4,600円。一覧表の提出が必要。',
                '管理台帳'=>'青空2,500円　星 空欄　森 確認済み0円　旧結果は内部確定・全社未送信',
                '到着簿'=>'星 1,000円 受領　森 0円 照合済み　海 未着',
            ]);
            $r[]=self::step(3,'不足照会','確定を差し戻し一覧表を依頼',['依頼先'=>'海'],'海は確認待ち','他社分は転記できます。空欄のままの配分はできません。',[],'到着簿と登録済みの額を突合します。',['確定を差し戻し一覧表を依頼','配分を確定']);
            $r[]=self::step(3,'一覧表転記','受領額を登録',['未入力の受領先'=>'星','星（円）'=>'1000','森の照合額（円）'=>'0'],'星は入力済み・森は確認済み0円','海からの回答を待ちます。',['台帳の変更'=>'海 登録済み・照会中　星 未入力　森 確認済み0円']);
            $r[]=self::waitFor('海の一覧表',3,'到着した額を登録してから合計します。');
            $r[]=self::step(3,'資料到着','海の負担額を登録',['海（円）'=>'1200'],'全社入力済み','全社分を合計し、上限を超える分を調整します。',['海の一覧表'=>'利用者負担額1,200円　受領']);
        } else {
            $r[]=self::step(3,'版の照合','相違を記録',['相違のある事業所'=>'星','照合した管理前負担（円）'=>$changed?'2500':'1000'],'星の相違を特定','旧版の利用を止め、送付した全事業所に状況を照会します。',[
                '送付控え'=>'結果票V1　青空2,500円　星1,500円　森0円　送付先 星・森',
                '一覧表と送付先台帳'=>$changed?'青空2,500円　星1,500円　森0円。星から訂正版 2,500円 到着。':'青空2,500円　星1,000円　森0円。原本再確認済み。',
                '受給者証'=>'青空が管理、月額上限4,600円',
            ],'送付控えと各社の最新原本を照合してください。');
            $r[]=self::step(3,'訂正連絡','旧版使用停止と状況照会',['送付先1'=>'星','送付先2'=>'森'],'全送付先に照会中','受領状況と提出済みの額を確認します。',['宛先記入順'=>'送付控えの記載順']);
            $r[]=self::waitFor('各社の回答',3,'結果票と請求済みの額を分けて照合します。');
            $r[]=self::step(3,'影響確認','請求への影響を記録',['請求訂正が必要な関係先数'=>$changed?'1':'0'],'影響範囲を確認',
                $changed?'支払決定済みの星と自治体に訂正方法を確認します。':'明細は全社一致。配布した票だけを差し替えます。',[
                '回答・提出状況'=>$changed?"青空2,500円・森0円・星1,500円で支払決定\n管理結果票は提出済み。星は訂正一覧に合わせて負担額の変更が必要。":"V1は配布用の転記ミス。全社未送信\n各社の明細と管理原本は {$ledger} で一致",
            ]);
            if ($changed) {
                $r[]=self::step(5,'訂正調整','訂正日程を連絡',['申立担当'=>'星','処理月（月）'=>'10'],'星と同月過誤の日程を共有','相手の請求は相手が訂正します。配分を先に揃えます。',['自治体の指示'=>'星が10月に同月過誤。管理側は提出済み結果票の修正情報が必要。青空・森の明細変更なし。']);
            }
        }
        $star=$changed?2100:1000;
        $sea=$missing?1100:0;
        $sum=2500+$star+$sea;
        $r[]=self::step(3,'管理額計算','上限管理を再計算',[],"管理後合計{$sum}円",'管理後の配分を各社の明細に照合します。',['配分条件'=>'青空、星、森、海（利用先のみ）の順に上限まで充当。本例では同順位なし。']);
        $r[]=self::step(3,'結果票作成','訂正結果票を作成',
            ['青空（円）'=>'2500','星（円）'=>(string)$star,'森（円）'=>'0']+($missing?['海（円）'=>'1100']:[]),
            '結果票V2作成済み','作成しただけです。旧版と区別して関係先へ送付します。',
            ['再計算結果'=>"青空 2,500円　星 {$star}円　森 0円".($missing?'　海 1,100円':'')."\n合計 {$sum}円"]);
        $r[]=self::step(3,'訂正連絡','関係先に訂正版を送付',['結果票の版'=>'V2'],'訂正結果票送付済み','各社で差し替えたことを確認します。');
        $r[]=self::waitFor('受領控え',3,'配布完了と請求処理の完了は区別します。');
        $r[]=self::step(3,'受領照合','全社の受領を記録',['星の控え'=>'H1','森の控え'=>'M2']+($missing?['海の控え'=>'U3']:[]),'全社受領済み',
            $changed?'自治体指示に沿って管理側の区分と再請求結果を照合します。':'各社の明細と結果票を照合します。',
            ['V2受領簿'=>'星 H1　森 M2'.($missing?'　海 U3':'')]);
        if ($changed) {
            $r[]=self::step(3,'区分訂正','管理情報を模擬送信',['処理区分（新規／修正／取消）'=>'修正'],'管理情報の修正版を送信','星による申立てと再請求を照会します。',['管理情報の下書き'=>'新規。旧情報は提出済み。自治体指示を参照。']);
            $r[]=self::waitFor('星の再請求と調整結果',5,'給付額の増減を照合します。');
            $r[]=self::step(5,'再請求照合','調整を確認',['星の給付減額（円）'=>'600'],'星の再請求結果確認済み','訂正後の明細を照合します。',['処理結果'=>'管理情報修正済み。星が申立て・再請求済み。費用25,000円、旧給付23,500円、新給付22,900円。']);
        }
        $r[]=self::step(3,'明細照合','全社の負担を照合',['負担額合計（円）'=>(string)$sum],'結果票と各社の明細が一致','訂正前の票と配布控えは追跡用に残しました。'.($changed?'':'初回提出は別の業務です。'),[
            '各社の最新明細'=>"青空 2,500円　星 {$star}円　森 0円".($missing?'　海 1,100円':'')]);
        return $r;
    }

    private static function overlap(bool $absence): array
    {
        $steps=[
            self::step(5,'返戻調査','重複候補を記録',['日（日）'=>'8','併用先'=>'星'],'同日記録を特定','併用自体では判断できません。利用事実を両社で突合します。',[
                '返戻通知'=>'同日算定の照会　8日　青空・星　放課後等デイサービス',
                '受給者証'=>'利用契約　青空・星　月10日',
                '青空の出欠原簿'=>$absence?'8日　欠席連絡あり':'8日　出席 15:00〜17:00 署名あり',
                '青空の実績'=>$absence?'8日　欠席時対応加算を請求':'8日　基本報酬を請求',
                '星の利用実績'=>'8日　基本報酬を請求',
            ]),
            self::step(5,'事実照会','原簿の確認を依頼',['照会先'=>'星'],'記録を保全・回答待ち','相手の記録と自治体の判断を待ちます。',[],'他社の明細を自所から修正できません。',['原簿の確認を依頼','自所の請求を削除']),
            self::waitFor('利用先と市の回答',5,'照会記録に基づき訂正主体を決めます。'),
            self::step(5,'訂正主体','訂正担当に連絡',['訂正する事業所'=>$absence?'青空':'星'],'訂正先を確認',
                $absence?'出欠の事実は残し、算定だけを訂正します。':'自所の原簿は正しいため変更しません。相手の処理を待ちます。',[
                    '事業所間の連絡記録'=>$absence?'星で実際に利用。青空は欠席。市の回答は本件の同日欠席加算を認めない。':'星で翌日分を誤転記。市の回答は本件の基本報酬の二重算定不可。星が日を訂正。']),
        ];
        if (!$absence) {
            $steps[]=self::waitFor('星の訂正控え',5,'重複が解消しました。返戻された自所の正しい明細を再提出します。');
        } else {
            $steps[]=self::step(1,'算定訂正','欠席記録を残して訂正',['8日の加算回数'=>'0'],'加算を除外','他の日を含めて再計算します。');
        }
        $steps[]=self::step(2,'再計算','明細を再計算',[],'給付9,000円','返戻原因を解消したので再確定できます。');
        return [...$steps,...self::resubmit('9000')];
    }

    private static function jobs(string $key): array
    {

        $steps=match($key) {
            'bus_locked','bus_sent','bus_paid'=>self::bus($key),
            'cap_copy','cap_change','cap_missing'=>self::management($key),
            'overlap','absence_overlap'=>self::overlap($key==='absence_overlap'),
        };
        return ['a'=>['青木 そら','2026-07','当月担当分',$steps]];
    }

    public static function apply(array &$runs,string $key,array $cmd): ?string
    {
        $run=$runs[$key]??[];
        $op=$cmd['op'];
        $jobs=self::jobs($key);
        if ($op==='start' && (!$run||$run['finished'])) {
            $runs[$key]=['positions'=>array_fill_keys(array_keys($jobs),0),
                'completed'=>$run['completed']??false,'finished'=>false,'last'=>null];
            return null;
        }
        if (!$run||$run['finished']) return '一覧で最新の状態を確認してください。';
        if ($op==='resume') return null;
        if ($op!=='submit') return '保存済みの演習を再開してください。';
        $id=$cmd['child'];
        if (!isset($jobs[$id])) return '担当と対象児童が一致しません。';
        $pos=$run['positions'][$id];
        [, $month,,$steps]=$jobs[$id];
        $step=$steps[$pos]??null;
        if (!$step || $cmd['period']!==$month || $cmd['stage']!==$step['stage'] || $cmd['step']!=='item-'.$pos)
            return '利用月、児童、工程または処理順が異なります。保存状態を照合してください。';
        $values=$cmd['values'];
        $verb=array_shift($values);
        if ($verb!==$step['verb']) return '現在の状態ではこの操作はできません。'.($step['hint']?:'履歴と照会先の回答を確認してください。');
        if (count($values)!==count($step['fields'])) return '入力欄の数を確認してください。';
        foreach (array_keys($step['fields']) as $i=>$label) {
            if ($values[$i]!==$step['fields'][$label]) {
                return '「'.$label.'」'.($values[$i]===''?'が未入力です。空欄は0と区別します。':'が資料と一致しません。').($step['hint']?:'対象月・対象者・最新の資料を照合してください。');
            }
        }
        $run['positions'][$id]++;
        $run['last']=$id;
        $run['finished']=true;
        foreach ($jobs as $child=>[,,,$route]) {
            if ($run['positions'][$child]<count($route)) $run['finished']=false;
        }
        if ($run['finished']) $run['completed']=true;
        $runs[$key]=$run;
        return null;
    }

    public static function view(string $key,array $run): array
    {
        $rows=[];
        foreach (self::jobs($key) as $id=>[$name,$month,$due,$steps]) {
            $pos=$run['positions'][$id];
            $step=$steps[$pos]??null;
            $previous=$steps[$pos-1]??null;
            $status=$previous['result']??'未処理';
            $statusKind=$step['kind']??'done';
            $papers=$history=$plan=[];
            foreach ($steps as $i=>$s) {
                if ($i<=$pos) $papers=array_replace($papers,$s['papers']);
                if ($i<$pos) $history[]=$s['verb'].'　'.$s['result'];
                $plan[]=['title'=>$s['phase'],'state'=>$i<$pos?'done':($i===$pos?'current':'later')];
            }
            $newPapers=array_keys($step['papers']??[]);
            if (!$newPapers && $step) $newPapers=array_keys($papers);
            $form=null;
            if ($step) {
                $form=['step'=>'item-'.$pos,'stage'=>$step['stage'],'hint'=>$step['hint'],
                    'labels'=>array_keys($step['fields']),'choices'=>$step['choices']?:[$step['verb']]];
            }
            $rows[]=compact('newPapers','id','name','month','due','pos','status','statusKind','papers','history','plan','form')
                +['note'=>$previous['note']??''];
        }
        return ['key'=>$key,'rows'=>$rows,'last'=>$run['last'],'finished'=>$run['finished']];
    }
}
