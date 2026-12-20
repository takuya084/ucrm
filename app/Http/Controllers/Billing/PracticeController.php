<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\Practice\{Courses,PracticeLab,PracticeOffice,PracticeDesk};
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PracticeController extends Controller
{
    public function __invoke(Request $request, PracticeLab $lab)
    {
        $owner = $this->facilityId().':'.$request->user()->getAuthIdentifier();
        $session = $request->session()->getId();
        $respond = fn (array $body) => response()->json($body,$body['status'] ?? 200,[
            'Cache-Control'=>'private, no-store',
        ]);
        abort_unless($request->header('X-Ucrm-Practice') === '1',403);
        abort_if($request->query->count() || !$request->expectsJson(),400);
        $receipt = $request->header('X-Practice-Receipt');
        abort_if($receipt !== null && !preg_match('/^[a-f0-9]{32}$/D', $receipt), 422);
        try {
            if ($request->isMethod('get')) return $respond($lab->read($owner,$session,$receipt));
            abort_unless($request->isJson(),415);
            $cmd = $request->json()->all();
            $op = $cmd['op'] ?? null;
            $keys = ['op','course','version'];
            if (!in_array($op,['start','variant','resume','submit','verify','restart','clear'],true)
                || !is_string($cmd['course'] ?? null) || (!isset(Courses::PLAN[$cmd['course']]) && !isset(PracticeDesk::TRACKS[$cmd['course']]) && !isset(PracticeOffice::GROUPS[$cmd['course']]))
                || !is_string($cmd['version'] ?? null)) abort(422);

            if (isset(PracticeDesk::TRACKS[$cmd['course']])) {
                abort_unless(in_array($op,['start','resume','submit'],true),422);
            }
            if (isset(PracticeDesk::TRACKS[$cmd['course']]) || isset(PracticeOffice::GROUPS[$cmd['course']])) {
                abort_unless(in_array($op,['start','resume','restart','submit'],true),422);
                if ($op==='submit') {
                    abort_unless(is_string($cmd['step']??null) && is_string($cmd['child']??null)
                        && is_int($cmd['stage']??null) && is_string($cmd['period']??null),422);
                }
            }
            if (in_array($op,['clear','restart'],true)) {
                $keys[] = 'confirmed';
                abort_unless(($cmd['confirmed'] ?? null)===true,422);
            }
            if (in_array($op,['submit','verify'],true)) {
                array_push($keys,'stage','child','step','period','values');
                abort_unless(is_array($cmd['values'] ?? null) && array_is_list($cmd['values']),422);
                // Laravel converts blank optional inputs to null.
                foreach ($cmd['values'] as $i=>$value) {
                    abort_unless($value===null || (is_string($value) && strlen($value)<=200),422);
                    $cmd['values'][$i]=$value ?? '';
                }
            }
            abort_if(array_diff(array_keys($cmd),$keys) || array_diff($keys,array_keys($cmd)),422);
            return $respond($lab->apply($owner,$session,$cmd,$receipt));
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            // No fallback connection and no input, personal record or path in responses.
            return $respond(['status'=>503,'error'=>'練習の準備または保存に失敗しました。通常の請求への切り替えは行いません。']);
        }
    }
}
