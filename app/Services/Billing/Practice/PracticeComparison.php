<?php

namespace App\Services\Billing\Practice;

/** View-only pairs. No form answers are projected before the server accepts a save. */
final class PracticeComparison
{
    /** Monthly cells must use all outstanding dates, including after a partial repair. */
    public static function month(array $step, bool $review): array
    {
        $points=self::make($step,$step['paper'],$review)['points'];
        $summary=[];
        foreach ([1,2,3] as $column) {
            $missing=[];
            foreach ($points as $point) {
                if ($point[2][$column]==='未入力') $missing[]=$point[0];
            }
            if ($missing) {
                $summary[]=implode('・',$missing).' 未登録';
            } elseif ($column===1 || !$points) {
                $summary[]=count($points).'日分登録済み';
            } else {
                $times=array_column(array_column($points,2),$column);
                $summary[]=min($times)===max($times) ? min($times) : min($times).'〜'.max($times);
            }
        }
        return $summary;
    }

    public static function make(array $step, array $paper, bool $review): array
    {
        $id = $step['id'];
        [$title, $headers, $rows] = $paper;
        $points = [];
        if ($title === '出欠原簿') {
            $record = $rows;
            if ($headers !== ['利用日','出欠','来所','退所'] || $rows !== $step['paper'][2]) {
                return ['title'=>'UCRM 登録内容','headers'=>$headers,'points'=>[],'focus'=>null];
            }
            $focus = ['attendance'=>0, 'arrival'=>1, 'departure'=>2][$id] ?? null;
            if ($focus !== null) {
                // The three corrections are applied to different days, in course order.
                foreach ([[1,2,3],[2],[3]] as $day=>$columns) {
                    if ($day < $focus || ($day === $focus && $review)) continue;
                    foreach ($columns as $column) $record[$day][$column] = '未入力';
                }
            }
            foreach ($rows as $i=>$line) {
                $points[] = [$line[0], [$line], $record[$i], $i === $focus ? array_keys($step['fields']) : []];
            }
            return ['title'=>'UCRM 登録内容','headers'=>$headers,'points'=>$points,'focus'=>$focus ?? 0,
                'date'=>$focus === null ? null : $rows[$focus][0]];
        }
        if ($title === '請求明細書' || $title === '算定条件表') {
            $statement = $title === '請求明細書';
            foreach ($rows as $row) {
                $label = $row[0];
                if (!isset($step['basisRows'][$label])) continue;
                $points[] = [$label, [$row], [$label, $step['basisRows'][$label]], []];
            }
            return ['title'=>$statement?'照合の根拠':'UCRM 計算前の登録','headers'=>['項目','根拠・条件'],
                'points'=>$points,'focus'=>$id === 'invoice'
                    ? array_search('保護者負担', array_column($points,0), true) : 0];
        }

        // A document entry can support several controls, or one control can need two entries.
        $labels = match ($id) {
            'renew'=>[['有効開始日'],['有効終了日']], 'limit'=>[['支給量']],
            'allocation'=>[['青空教室'],['3　調整あり'],['受領日']],
            'receive'=>[['星の家'],['星の家'],['受領印']],
            'sent'=>[['送信'],['送信']], 'paid'=>[['前回まで','今回'],['今回']],
            'grant'=>[['支払日'],['児童別給付額','調整']], 'proxy'=>[['配布']],
            'claim'=>[['提出日'],['控え番号']], 'repair'=>[['証番号']],
            'correct'=>[['訂正理由'],['入金済み','訂正後']],
            'notify'=>[['案内日'],['入金済み','訂正後','案内日']],
            'refund'=>[['返金日'],['返金額'],['入金済み','訂正後','返金日','返金額']],
            'balance'=>[['入金済み','訂正後','返金額']],
            default=>[],
        };
        foreach ($step['fields'] as $i=>$field) {
            [$label,$type,$value] = $field;
            if ($type === 'optional') continue;
            $source = [];
            if (isset($labels[$i])) {
                foreach ($labels[$i] as $name) {
                    $matches = array_filter($rows, fn($row)=>in_array($name,$row,true));
                    if (count($matches)!==1) {
                        $source = [];
                        break;
                    }
                    $source[] = reset($matches);
                }
            } elseif (!$labels && count($rows)===1 && $rows===$step['paper'][2]) {
                $source = $rows;
            }
            $record = $field[3] ?? '未記録';
            if ($id === 'limit') $record = '5回';
            if ($id === 'paid' && $i === 0) $record = $source[0][2] ?? '参照不可';
            if ($review) {
                $record = match ($type) {
                    'checkbox'=>'確認を記録', 'reason'=>'理由を記録',
                    'number'=>$id==='limit' ? $value.'回' : number_format((int)$value).'円',
                    default=>$value,
                };
            }
            $name = $type === 'checkbox' ? '対象・実施内容' : $label;
            $points[] = [$name, $source, [$name,$record], [$i]];
        }
        if (!$points) {
            $name = $id==='release' ? '保留理由と確認日' : '控え番号と結果';
            $points[] = [$name, $rows===$step['paper'][2] ? $rows : [],
                [$name, $review ? $step['result'] : $step['current']], []];
        }
        return ['title'=>'UCRM 登録内容','headers'=>['項目','保存値'],'points'=>$points,'focus'=>0];
    }
}
