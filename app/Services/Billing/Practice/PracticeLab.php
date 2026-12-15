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

    public function read(string $owner, string $session): array
    {
        return $this->access($owner, $session, null);
    }

    public function apply(string $owner, string $session, array $command): array
    {
        return $this->access($owner, $session, $command);
    }

    private function access(string $owner, string $session, ?array $command): array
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
            $course = null;
            if ($command !== null) {
                if (!hash_equals($stamp($state['version']),$command['version'])) {
                    return ['error'=>'練習の保存状態またはログインが変わりました。再読み込みしてから続けてください。','status'=>409];
                }
                $course = $command['course'];
                $error = $this->transition($state['runs'], $course, $command);
                if ($error) return ['error'=>$error,'status'=>422];
                if ($command['op'] !== 'resume') {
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
            return ['version'=>$stamp($state['version']), 'catalog'=>$all,
                'lesson'=>$course && in_array($command['op'],['start','resume','submit','verify','restart'],true)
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
        if ($op==='restart' || ($op==='start' && !isset($run['at']))) {
            $runs[$key] = ['at'=>0,'review'=>false,'completed'=>$run['completed']];
            return null;
        }
        if (!isset($run['at']) || $op==='start') return '一覧から練習を開始または再開してください。';
        if ($op==='resume') return null;

        $step = Courses::activity($key,$run['at']);
        $month = Courses::catalog()[$key]['month'];
        if ($cmd['period'] !== $month || $cmd['child'] !== 'sora') {
            return '原簿の利用月と児童名を確認しましょう。別の記録は変更しません。';
        }
        if ($cmd['step'] !== $step['id'] || $cmd['stage'] !== $step['stage'] || $op !== ($run['review']?'verify':'submit')) {
            return '先に、一覧に表示された対象の工程と操作を確認してください。';
        }
        if ($op==='submit') {
            $expected = array_column($step['fields'],2);
            if ($cmd['values'] !== $expected) {
                foreach ($expected as $i=>$value) {
                    if (($cmd['values'][$i] ?? null) !== $value) {
                        return '「'.$step['fields'][$i][0].'」が資料と一致しません。'.$step['reason'];
                    }
                }
                return '対象外の入力が含まれています。';
            }
            $runs[$key]['review'] = true;
        } else {
            if ($cmd['values'] !== [$step['result']]) return '保存結果と資料を見比べ、実際に変わった内容を選びましょう。';
            if ($run['at']+1 === count(Courses::PLAN[$key][1])) {
                $runs[$key] = ['completed'=>true];
            } else {
                $runs[$key]['at']++;
                $runs[$key]['review'] = false;
            }
        }
        return null;
    }

    private function view(string $key, array $run): array
    {
        $plan = Courses::PLAN[$key][1];
        $at = $run['at'] ?? count($plan);
        $results = [];
        $stages = [];
        foreach ($plan as $i=>$id) {
            $activity = Courses::activity($key,$i);
            $stages[$activity['stage']] = $i;
            if ($i<$at || ($i===$at && $run['review'])) {
                $results[] = ['stage'=>$activity['stage'],'column'=>$activity['column'],'text'=>$activity['result']];
            }
        }
        if (!isset($run['at'])) return ['key'=>$key,'results'=>$results,'finished'=>true];

        $step = Courses::activity($key,$at);
        $guide = BillingGuide::all();
        $flow = [];
        foreach (BillingFlow::STAGES as $i=>$name) {
            $num=$i+1;
            $status = match (true) {
                !isset($stages[$num]) => 'none',
                $stages[$num] < $at => 'complete',
                $step['stage'] !== $num => 'upcoming',
                $step['issue'] && !$run['review'] => 'problem',
                default => 'active',
            };
            $flow[] = ['key'=>$name,'title'=>$guide['stages'][$name]['title'],'status'=>$status,
                'alerts'=>(int)($status==='problem'),'done'=>(int)($status==='complete'),'total'=>1];
        }
        $fields=[];
        foreach ($step['fields'] as [$label,$type,$answer]) {
            if (is_array($type)) sort($type);
            $fields[] = compact('label','type');
        }
        $how = implode('、',array_map(fn($f)=>$f[0].'は「'.$f[2].'」',$step['fields']));
        $review = $run['review'];
        if ($review) {
            $choices = [$step['result'],'変更なし','別の児童も更新'];
            sort($choices);
            $fields = [['label'=>'今回の保存結果','type'=>$choices]];
        }
        return [
            'key'=>$key,'results'=>$results,'finished'=>false,'review'=>$review,'flow'=>$flow,
            'context'=>Courses::context($key,$step),
            'id'=>$step['id'],'stage'=>$step['stage'],'column'=>$step['column'],'button'=>$step['button'],
            'source'=>$step['source'],'issue'=>$step['issue'],'fields'=>$fields,
            'why'=>$review ? $step['reason'] : null,
            'hint'=>$review ? '保存した内容と同じものを選びます。' : $how.'。対象と内容を確かめてから記録します。',
        ];
    }
}
