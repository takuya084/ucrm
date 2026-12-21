<?php
namespace App\Services\Billing\Nhif;

/**
 * Isolated comparison of documented examples, not a selectable production policy.
 * No serialization to K41 until the competent authority has confirmed the rule.
 */
final class HouseholdWorksheet
{
    public static function compare(array $rows, int $cap, string $source): array
    {
        if ($cap<=0 || !$rows || !in_array($source,['qa-example','same-rank-cost'],true)) {
            throw new \DomainException('世帯上限・根拠が未確認です。');
        }
        $keys=[];
        foreach ($rows as $row) {
            if (($row['state']??null)!=='verified' || !is_int($row['amount']??null) || !is_int($row['cost']??null)
                || $row['amount']<0 || $row['cost']<$row['amount'] || $row['amount']>$cap
                || empty($row['child']) || empty($row['office']) || isset($keys[$row['child']][$row['office']])) {
                throw new \DomainException('未受領・未入力・確認待ち・重複の明細は調整できません。');
            }
            $keys[$row['child']][$row['office']]=true;
        }
        if (count($keys)<2 || !in_array(1,array_column($rows,'office'),true)) throw new \DomainException('管理行不足');
        $order=array_keys($rows);
        // In the appendix ① denotes the managing office. Input order within that office is an example only.
        usort($order, static function ($a,$b) use ($rows,$source) {
            $left=$rows[$a]; $right=$rows[$b];
            $manager=($right['office']===1)<=>($left['office']===1);
            if ($manager || $left['office']===1 || $source==='qa-example') return $manager;
            return $right['cost']<=>$left['cost'];
        });
        $balance=$cap;
        $managed=0;
        foreach ($order as $i) {
            $rows[$i]['adjusted']=min($balance,$rows[$i]['amount']);
            $balance-=$rows[$i]['adjusted'];
            if ($rows[$i]['office']===1) $managed+=$rows[$i]['adjusted'];
        }
        $total=array_sum(array_column($rows,'amount'));
        if ($managed===$cap && $total===$cap) throw new \DomainException('上限と同額の境界事例は確認が必要です。');
        return ['rows'=>$rows,'result'=>$managed===$cap?1:($total<=$cap?2:3),
            'fee_candidate'=>count(array_unique(array_column($rows,'office')))>1];
    }
}
