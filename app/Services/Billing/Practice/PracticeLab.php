<?php

namespace App\Services\Billing\Practice;

use App\Services\Billing\{BillingFlow,BillingGuide};
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * A lab record has no production identifiers, amounts or user input.
 * One private, authenticated snapshot for each staff/facility pair. Single host only.
 */
final class PracticeLab
{
    private const VERSION = 1;

    public function __construct(private ?string $directory = null)
    {
        $this->directory ??= storage_path('app/billing-lessons');
    }

    public function read(string $owner, string $session, ?string $receipt = null): array
    {
        return $this->access($owner, $session, null, $receipt);
    }

    public function apply(string $owner, string $session, array $command, ?string $receipt = null): array
    {
        return $this->access($owner, $session, $command, $receipt);
    }

    private function access(string $owner, string $session, ?array $command, ?string $receipt = null): array
    {
        $dir = $this->directory;
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) {
            throw new RuntimeException('Practice storage unavailable');
        }
        $subject = hash('sha256','practice:v1:'.$owner);
        $path = $dir.'/'.$subject;
        if (is_link($dir) || is_link($path) || is_link($path.'.lock')) {
            throw new RuntimeException('Invalid practice storage');
        }
        $lock = @fopen($path.'.lock','c');
        if (!$lock) throw new RuntimeException('Practice storage unavailable');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Practice lock unavailable');
            clearstatcache(true, $path);
            $state = ['owner'=>$subject, 'schema'=>self::VERSION, 'version'=>'initial', 'runs'=>[]];
            if (file_exists($path)) {
                $raw = file_get_contents($path);
                $state = json_decode(Crypt::decryptString($raw),true,32,JSON_THROW_ON_ERROR);
                if ($state['owner'] !== $subject || $state['schema'] !== self::VERSION || !is_array($state['runs'])) {
                    throw new RuntimeException('Invalid practice snapshot');
                }
            }
            $stamp = fn ($version) => hash_hmac('sha256',$subject.'|'.$session.'|'.$version,config('app.key'));
            // A lost response can be read back without replaying the operation.
            // Only the last commit by this owner in this login can match.
            $proof = $receipt === null ? null : $stamp('receipt:'.$receipt);
            $recovered = $command === null && $proof !== null && hash_equals($state['proof'] ?? '', $proof);
            $course = $recovered ? $state['last_course'] : null;
            if ($command !== null) {
                if (!hash_equals($stamp($state['version']),$command['version'])) {
                    return ['error'=>'練習の保存状態またはログインが変わりました。再読み込みしてから続けてください。','status'=>409];
                }
                $course = $command['course'];
                $error = match (true) {
                    isset(PracticeDesk::TRACKS[$course]) => PracticeDesk::apply($state['runs'],$course,$command),
                    isset(PracticeOffice::GROUPS[$course]) => PracticeOffice::apply($state['runs'],$course,$command),
                    default => $this->transition($state['runs'],$course,$command),
                };
                if ($error) return ['error'=>$error,'status'=>422];
                if ($command['op'] !== 'resume') {
                    $state['proof'] = $proof;
                    $state['last_course'] = $command['op'] === 'clear' ? null : $course;
                    $state['version'] = bin2hex(random_bytes(16));
                    $data = Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR));
                    $temp = $path.'.'.$state['version'];
                    try {
                        if (file_put_contents($temp,$data) !== strlen($data) || !chmod($temp,0600) || !rename($temp,$path)) {
                            throw new RuntimeException('Practice save failed');
                        }
                    } finally {
                        if (is_file($temp)) unlink($temp);
                    }
                }
            }
            $all = Courses::catalog();
            foreach ($all as $key => &$item) {
                $run = $state['runs'][$key] ?? [];
                $item['completed'] = $run['completed'] ?? false;
                $item['active'] = isset($run['at']);
            }
            unset($item);
            return ['version'=>$stamp($state['version']), 'catalog'=>$all, 'recovered'=>$recovered,
                'workshops'=>PracticeDesk::catalog($state['runs']),
                'desk'=>isset(PracticeDesk::TRACKS[$course]) ? PracticeDesk::view($course,$state['runs'][$course]) : null,
                'offices'=>PracticeOffice::catalog($state['runs']),
                'office'=>isset(PracticeOffice::GROUPS[$course]) ? PracticeOffice::view($course,$state['runs'][$course]) : null,
                'lesson'=>isset($all[$course]) && ($recovered || in_array($command['op'],['start','variant','resume','submit','verify','restart'],true))
                    ? $this->view($course,$state['runs'][$course]) : null];
        } finally {
            fclose($lock);
        }
    }

    private function transition(array &$runs, string $key, array $cmd): ?string
    {
        $op = $cmd['op'];
        $run = $runs[$key] ?? ['completed'=>false];
        if ($op==='clear') {
            $runs[$key]['completed'] = false;
            return null;
        }
        if ($op==='variant' && (!$run['completed'] || isset($run['at']))) {
            return '先に今の練習を終えてください。';
        }
        if ($op==='restart' || $op==='variant' || ($op==='start' && !isset($run['at']))) {
            $alternate = $op==='restart' ? ($run['alternate'] ?? false) : $op==='variant';
            $runs[$key] = ['at'=>0,'alternate'=>$alternate,'review'=>false,'completed'=>$run['completed']];
            return null;
        }
        if (!isset($run['at']) || $op==='start') return '一覧から練習を開始または再開してください。';
        if ($op==='resume') return null;

        $alternate = $run['alternate'] ?? false;
        $step = Courses::activity($key,$run['at'],$alternate);
        $month = Courses::catalog()[$key]['month'];
        if ($cmd['period'] !== $month || $cmd['child'] !== ($alternate?'hinata':'sora')) {
            return '原簿の利用月と児童名を確認しましょう。別の記録は変更しません。';
        }
        if ($cmd['step'] !== $step['id'] || $cmd['stage'] !== $step['stage'] || $op !== ($run['review']?'verify':'submit')) {
            return '先に、一覧に表示された対象の工程と操作を確認してください。';
        }
        if ($op==='submit') {
            if (count($cmd['values'])!==count($step['fields'])) return '入力項目を確認してください。';
            foreach ($step['fields'] as $i=>[$label,$type,$expected]) {
                $value = $cmd['values'][$i];
                if ($type==='optional') continue; // Never persist notes.
                if ($type==='reason') {
                    if (!preg_match('/実績/u',$value)) return '台帳の訂正理由を確認し、何を訂正したか記入してください。';
                } elseif ($value!==$expected) {
                    return '「'.$label.'」を見直してください。'.$step['paper'][0].'の記載と一致しません。'.$step['reason'];
                }
            }
            $runs[$key]['review'] = true;
        } else {
            if ($cmd['values'] !== [$step['result']]) return '表示された記録が変わりました。保存状態を読み直してください。';
            if ($run['at']+1 === count(Courses::PLAN[$key][1])) {
                $runs[$key] = ['completed'=>true,'alternate'=>$alternate];
            } else {
                $runs[$key]['at']++;
                $runs[$key]['review'] = false;
            }
        }
        return null;
    }

    private static function voucher(string $step,bool $review,bool $alternate,string $key): ?array
    {
        $share=$alternate?'1,200円':'1,000円';
        return match(true) {
            ($step==='invoice' && $review) || $step==='deliver' =>
                ['利用料請求書','ご請求金額',$share,'ご利用分の利用者負担額','8月9日 発行'],
            $step==='paid' && $review =>
                ['領収書','今回の領収金額',$key==='guardian'?'800円':$share,'利用者負担金として',$alternate?'8月21日 受領':'8月20日 受領'],
            $step==='proxy'=>
                ['法定代理受領額通知書','代理受領額',$alternate?'10,800円':'9,000円','障害児通所給付費',$alternate?'9月16日 受領':'9月15日 受領'],
            default=>null,
        };
    }

    private function view(string $key, array $run): array
    {
        $alternate = $run['alternate'] ?? false;
        $child = $alternate?'hinata':'sora';
        $plan = Courses::PLAN[$key][1];
        $at = $run['at'] ?? count($plan);
        $results = [];
        $stages = [];
        foreach ($plan as $i=>$id) {
            $activity = Courses::activity($key,$i,$alternate);
            $stages[$activity['stage']] = $i;
            if ($i<$at || ($i===$at && $run['review'])) {
                $results[] = ['id'=>$id,'stage'=>$activity['stage'],'column'=>$activity['column'],
                    'text'=>$activity['result'],'after'=>$activity['after']];
            }
        }
        $route = array_map(static fn($i)=>[
            'id'=>$plan[$i], 'stage'=>Courses::activity($key,$i,$alternate)['stage'],
            'state'=>$i<$at?'done':($i===$at?($run['review']?'review':'current'):'later'),
        ],array_keys($plan));
        if (!isset($run['at'])) return compact('key','results','child','alternate','route')+['finished'=>true];

        $step = Courses::activity($key,$at,$alternate);
        $guide = BillingGuide::all();
        $flow = [];
        foreach (BillingFlow::STAGES as $i=>$name) {
            $num=$i+1;
            $status = match (true) {
                !isset($stages[$num]) => $num===3 && $key==='ordinary' ? 'none' : 'outside',
                $stages[$num] < $at || ($stages[$num] === $at && $run['review'] && $step['id']!=='calculate') => 'complete',
                $step['stage'] !== $num => 'upcoming',
                $step['issue'] && !$run['review'] => 'problem',
                default => 'active',
            };
            $flow[] = ['key'=>$name,'title'=>$guide['stages'][$name]['title'],'status'=>$status==='outside'?'none':$status,
                'outside'=>$status==='outside',
                'alerts'=>(int)($status==='problem'),'done'=>(int)($status==='complete'),'total'=>1];
        }
        $review = $run['review'];
        $context = $step['initial'];
        foreach ($results as $item) {
            if ($item['stage']!==$step['stage']) continue;
            if ($item['id']==='reject' && $step['id']==='receipt') continue;
            if ($step['stage']===1 && $item['id']!==$step['id']) continue; // Different day.
            foreach ($item['after'] as $i=>$text) $context[$i]=$text;
        }
        if ($step['stage']===1 && $step['id']!=='release') {
            $context=array_replace($context,PracticeComparison::month($step,$review));
            $context[5] = $review && $step['id']==='close' ? $step['result'] : '未締め';
        }
        $fields = [];
        if (!$review) {
            foreach ($step['fields'] as $field) {
                [$label,$type]=$field;
                $fields[]=['label'=>$label,'type'=>$type,'initial'=>$field[3]??''];
            }
        }
        $next = isset($plan[$at+1]) ? $plan[$at+1] : null;
        $paper = $review && $step['id']==='calculate' ? $step['statement'] : $step['paper'];
        return compact('key','child','alternate','results','review','flow','route','fields','context','next','paper')+[
            'finished'=>false,'id'=>$step['id'],'stage'=>$step['stage'],'column'=>$step['column'],
            'button'=>$step['button'],'submit'=>$step['submit'],'issue'=>$step['issue'],
            'current'=>$review ? $step['result'] : $step['current'],
            'comparison'=>PracticeComparison::make($step, $paper, $review),
            'why'=>$step['reason'],
            'voucher'=>self::voucher($step['id'],$review,$alternate,$key),
        ];
    }
}
