<?php

namespace Tests\Feature\Billing;

use App\Models\{Facility,Staff,User};
use App\Services\Billing\BillingPractice;
use App\Services\Billing\Practice\{Courses,PracticeLab,PracticeDesk};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,File,Http,Mail,Notification,Queue,Storage};
use Tests\TestCase;

class PracticeLabTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/billing/practice/lab';
    private const HEADERS = ['X-Ucrm-Practice'=>'1'];
    private string $root;
    private User $first;
    private User $second;

    public function test_guide_tracks_source_entries_and_fails_closed_if_missing_or_ambiguous(): void
    {
        $step = Courses::activity('grant', 0);
        $paper = $step['paper'];
        $paper[2] = array_reverse($paper[2]);
        $make = fn($document)=>\App\Services\Billing\Practice\PracticeComparison::make($step,$document,false)['points'];
        $this->assertSame('支払日', $make($paper)[0][1][0][0]);
        $this->assertSame('児童別給付額', $make($paper)[1][1][0][0]);
        array_pop($paper[2]);
        $this->assertSame([], $make($paper)[0][1]);
        $paper[2][] = $paper[2][0];
        $this->assertSame([], $make($paper)[1][1]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials()->withCookie(config('session.cookie'), bin2hex(random_bytes(20)));
        $this->root = storage_path('framework/testing/lab-'.bin2hex(random_bytes(12)));
        $this->app->instance(PracticeLab::class,new PracticeLab($this->root));
        $facility = Facility::create(['designated_date'=>'2020-04-01','service_type'=>'houday','name'=>'架空の青空',
            'facility_code'=>'1234567890','area_category_code'=>'01','capacity_per_day'=>10,'billing_type'=>'free','is_active'=>true]);
        foreach (['first'=>'leader','second'=>'admin'] as $name=>$role) {
            $this->$name=User::factory()->create();
            Staff::create(['facility_id'=>$facility->id,'user_id'=>$this->$name->id,'name'=>'架空職員','role'=>$role,'is_active'=>true]);
        }
        $this->actingAs($this->first);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function read(): array
    {
        return $this->getJson(self::URL,self::HEADERS)->assertOk()->json();
    }

    private function send(array $command, int $status=200): array
    {
        return $this->postJson(self::URL,$command,self::HEADERS)->assertStatus($status)->json();
    }

    public function test_every_operation_and_result_check_is_required_and_has_no_business_side_effects(): void
    {
        Http::fake();
        Storage::fake('local');
        Storage::fake('public');
        $queries=[];
        DB::listen(function($event) use (&$queries) {
            if (!preg_match('/^\s*select\b/i',$event->sql)) $queries[]=$event->sql;
        });
        $data=$this->read();
        $this->assertCount(15,$data['catalog']);
        $this->assertSame([],array_diff_key(BillingPractice::scenarios(),$data['catalog']));
        foreach (Courses::PLAN as $key=>[$goal,$steps]) {
            $data=$this->send(['course'=>$key,'op'=>'start','version'=>$data['version']]);
            foreach ($steps as $i=>$id) {
                $lesson=$data['lesson'];
                $this->assertSame($id,$lesson['id']);
                $this->assertCount(9,$lesson['flow']);
                $this->assertFalse($lesson['review']);
                $this->assertFalse($data['catalog'][$key]['completed']);
                $source=Courses::activity($key,$i);
                $base=['course'=>$key,'child'=>'sora','period'=>$data['catalog'][$key]['month'],'stage'=>$lesson['stage'],'step'=>$id];
                $answer=['version'=>$data['version'],'op'=>'submit','values'=>array_column($source['fields'],2)]+$base;
                $this->send(['child'=>'hinata']+$answer,422);
                $this->send(['period'=>'2025-01']+$answer,422);
                $this->send(['op'=>'verify']+$answer,422);
                $this->send(['values'=>['wrong']]+$answer,422);
                $saved=$this->send($answer);
                $this->assertTrue($saved['lesson']['review']);
                $this->assertSame([], $saved['lesson']['fields']);
                foreach ($source['after'] as $column=>$text) {
                    $this->assertSame($text,$saved['lesson']['context'][$column]);
                }
                $this->assertFalse($saved['catalog'][$key]['completed']);
                $this->send($answer,409);
                $verify=['version'=>$saved['version'],'op'=>'verify','values'=>[$source['result']]]+$base;
                $this->send(['values'=>['変更なし']]+$verify,422);
                $data=$this->send($verify);
            }
            $this->assertTrue($data['lesson']['finished']);
            $this->assertTrue($data['catalog'][$key]['completed']);
        }
        $this->assertSame([],$queries);
        $this->assertSame([],Storage::disk('local')->allFiles());
        $this->assertSame([],Storage::disk('public')->allFiles());
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
        $this->assertCount(2,File::files($this->root));
        foreach (File::files($this->root) as $file) {
            $this->assertStringNotContainsString('ordinary',$file->getContents());
            $this->assertStringNotContainsString('wrong',$file->getContents());
        }
    }

    public function test_all_variants_use_their_own_child_evidence_and_fields(): void
    {
        $data=$this->read();
        $this->assertSame(['基礎','通常業務','例外対応','総合演習'],array_values(array_unique(array_column($data['catalog'],'group'))));
        foreach (Courses::PLAN as $key=>[$goal,$steps]) {
            $this->send(['op'=>'variant','course'=>$key,'version'=>$data['version']],422);
            foreach (['start'=>'sora','variant'=>'hinata'] as $op=>$child) {
                $data=$this->send(['op'=>$op,'course'=>$key,'version'=>$data['version']]);
                foreach ($steps as $i=>$id) {
                    $s=$data['lesson'];
                    $this->assertSame($child,$s['child']);
                    $this->assertCount(3,$s['paper']);
                    $this->assertArrayNotHasKey('hint',$s);
                    if (in_array($id,['close','calculate','release','invoice','review','prepare','claim_result'])) {
                        $this->assertSame([],$s['fields']);
                    }
                    $base=['step'=>$id,'course'=>$key,'child'=>$child,'period'=>$data['catalog'][$key]['month'],'stage'=>$s['stage']];
                    $activity=Courses::activity($key,$i,$op==='variant');
                    $input=['op'=>'submit','values'=>array_column($activity['fields'],2),'version'=>$data['version']]+$base;
                    $this->send(['child'=>$child==='sora'?'hinata':'sora']+$input,422);
                    $this->send(['stage'=>0]+$input,422);
                    if ($op==='variant') {
                        $previous=array_column(Courses::activity($key,$i)['fields'],2);
                        if ($previous!==$input['values']) $this->send(['values'=>$previous]+$input,422);
                    }
                    $saved=$this->send($input);
                    $this->assertSame([],$saved['lesson']['fields']);
                    $this->assertSame($activity['result'],$saved['lesson']['current']);
                    foreach ([$s, $saved['lesson']] as $view) {
                        $pairs = $view['comparison'];
                        $this->assertArrayHasKey($pairs['focus'], $pairs['points']);
                        foreach ($pairs['points'] as [$label,$source,$registered,$inputs]) {
                            $this->assertNotEmpty($label);
                            $this->assertSame($label,$registered[0]);
                            $this->assertNotEmpty($source);
                            $this->assertCount(count($pairs['headers']),$registered);
                            foreach ($source as $entry) $this->assertContains($entry,$view['paper'][2]);
                            foreach ($inputs as $field) $this->assertArrayHasKey($field,$s['fields']);
                            if ($view['paper'][0]==='出欠原簿') {
                                $this->assertSame($source[0][0],$registered[0]);
                                if ($id==='close') $this->assertSame($source[0],$registered);
                            }
                        }
                    }
                    if ($id==='calculate') {
                        $this->assertSame(['利用日数','単位数','加算・減算','単位単価','総費用額','保護者負担','国保連請求'],
                            array_column($saved['lesson']['comparison']['points'],0));
                    }
                    $data=$this->send(['op'=>'verify','values'=>[$activity['result']],'version'=>$saved['version']]+$base);
                }
                $this->assertTrue($data['lesson']['finished']);
                $this->assertTrue($data['catalog'][$key]['completed']);
            }
        }
    }

    public function test_personal_scope_concurrency_resumption_and_confirmed_resets_are_independent(): void
    {
        $data=$this->read();
        $start=['op'=>'start','course'=>'proxy','version'=>$data['version']];
        $a=$this->send($start);
        $this->actingAs($this->second);
        $this->assertFalse($this->read()['catalog']['proxy']['active']);
        $this->send($start,409);
        $b=$this->send(['version'=>$this->read()['version']]+$start);
        $this->actingAs($this->first);
        $this->send(['op'=>'resume','version'=>$b['version']]+$start,409);
        $resume=$this->send(['op'=>'resume','version'=>$a['version']]+$start);
        $this->assertSame($a['lesson'],$resume['lesson']);
        $common=['course'=>'proxy','step'=>'proxy','child'=>'sora','period'=>'2026-07','stage'=>9];
        $this->send(['op'=>'submit','version'=>$a['version'],'values'=>['9000','2026-09-16']]+$common,422);
        $a=$this->send(['op'=>'submit','version'=>$a['version'],'values'=>['2026-09-16','手渡し']]+$common);
        $a=$this->send(['op'=>'verify','version'=>$a['version'],'values'=>['代理受領通知配布済み']]+$common);
        $this->assertTrue($a['catalog']['proxy']['completed']);
        $this->send(['op'=>'restart','version'=>$a['version']]+$start,422);
        $a=$this->send(['op'=>'restart','version'=>$a['version'],'confirmed'=>true]+$start);
        $this->assertTrue($a['catalog']['proxy']['completed']);
        $this->send(['op'=>'clear','version'=>$a['version'],'confirmed'=>false]+$start,422);
        $a=$this->send(['op'=>'clear','version'=>$a['version'],'confirmed'=>true]+$start);
        $this->assertFalse($a['catalog']['proxy']['completed']);
        $this->assertTrue($a['catalog']['proxy']['active']);
        $this->actingAs($this->second);
        $this->assertSame($b['version'],$this->read()['version']);
        $this->assertTrue($this->read()['catalog']['proxy']['active']);
    }

    public function test_stamp_is_bound_to_facility_and_login_and_preparation_failure_does_not_create_a_run(): void
    {
        $lab = app(PracticeLab::class);
        $state = $lab->read('1:7','login-a');
        $start = ['op'=>'start','course'=>'attendance','version'=>$state['version']];
        $this->assertSame(409,$lab->apply('2:7','login-a',$start)['status']);
        $this->assertSame(409,$lab->apply('1:7','login-b',$start)['status']);
        $lab->apply('1:7','login-a',$start);
        $this->assertTrue($lab->read('1:7','login-b')['catalog']['attendance']['active']);
        $this->assertFalse($lab->read('2:7','login-a')['catalog']['attendance']['active']);

        $blocked = $this->root.'/unavailable';
        file_put_contents($blocked,'keep');
        $this->app->instance(PracticeLab::class,new PracticeLab($blocked));
        $this->getJson(self::URL,self::HEADERS)->assertStatus(503)->assertJsonMissingPath('catalog');
        $this->send($start,503);
        $this->assertSame('keep',file_get_contents($blocked));
        $this->app->instance(PracticeLab::class,$lab);
        $this->assertFalse($this->read()['catalog']['attendance']['active']);
    }

    public function test_rejects_direct_routes_wrong_role_invalid_commands_and_corrupt_storage(): void
    {
        $this->getJson(self::URL)->assertForbidden();
        $this->getJson(self::URL.'?user_id=2',self::HEADERS)->assertStatus(400);
        $data=$this->read();
        $start=['op'=>'start','course'=>'attendance','version'=>$data['version']];
        foreach ([['user_id'=>2],['path'=>'other'],['op'=>'publish'],['course'=>'none'],['facility_id'=>1]] as $bad) {
            $this->send($bad+$start,422);
        }
        $this->postJson('/billing/workflow/action',$start,self::HEADERS)->assertForbidden();
        $this->send($start);
        $file=collect(File::files($this->root))->first(fn($f)=>!str_ends_with($f->getFilename(),'.lock'));
        file_put_contents($file->getPathname(),'damaged');
        $this->getJson(self::URL,self::HEADERS)->assertStatus(503);
        $this->send($start,503);
        $this->assertSame('damaged',$file->getContents());
        $this->first->staff()->update(['role'=>'staff']);
        $this->getJson(self::URL,self::HEADERS)->assertForbidden();
        auth()->logout();
        $this->getJson(self::URL,self::HEADERS)->assertUnauthorized();
    }

    public function test_response_loss_can_be_checked_once_without_replaying_or_changing_progress(): void
    {
        $header=self::HEADERS+['X-Practice-Receipt'=>str_repeat('a',32)];
        $cmd=['op'=>'start','course'=>'basics','version'=>$this->read()['version']];
        $current=$this->postJson(self::URL,$cmd,$header)->assertOk()->json();
        $recovered=$this->getJson(self::URL,$header)->assertOk()->assertJsonPath('recovered',true)->json();
        $this->assertSame($current['version'],$recovered['version']);
        $this->assertSame($current['lesson'],$recovered['lesson']);
        $this->assertNull($this->read()['lesson']);
        $this->getJson(self::URL,self::HEADERS+['X-Practice-Receipt'=>'invalid'])->assertStatus(422);
        $this->actingAs($this->second);
        $this->getJson(self::URL,$header)->assertOk()->assertJsonPath('recovered',false)->assertJsonPath('lesson',null);
        $this->actingAs($this->first);
        $this->send($cmd,409);
        $this->send(['op'=>'start','course'=>'month_team','version'=>$current['version']]);
        $this->getJson(self::URL,$header)->assertOk()->assertJsonPath('recovered',false)->assertJsonPath('lesson',null);
    }

    public function test_monthly_summary_keeps_remaining_dates_and_independent_checks(): void
    {
        $data=$this->read();
        $data=$this->send(['version'=>$data['version'],'course'=>'attendance','op'=>'start']);
        foreach (['attendance','arrival','departure'] as $i=>$id) {
            $activity=Courses::activity('attendance',$i);
            $cmd=['step'=>$id,'child'=>'sora','stage'=>1,'period'=>'2026-07','course'=>'attendance'];
            $saved=$this->send(['version'=>$data['version'],'op'=>'submit','values'=>array_column($activity['fields'],2)]+$cmd);
            $this->assertSame(['3日分登録済み',$i===0?'7/6 未登録':'14:15〜15:00',$i<2?'7/7 未登録':'17:00〜17:30',
                '開始前に照合済み','開始前に確認済み','未締め'],$saved['lesson']['context']);
            $this->assertSame('review',$saved['lesson']['route'][$i]['state']);
            $this->assertSame('later',$saved['lesson']['route'][3]['state']);
            $data=$this->send(['version'=>$saved['version'],'op'=>'verify','values'=>[$activity['result']]]+$cmd);
            $this->assertSame('done',$data['lesson']['route'][$i]['state']);
        }
    }

    public function test_team_assignments_have_separate_evidence_gates_and_no_business_effects(): void
    {
        Http::fake();
        Storage::fake('local');
        Storage::fake('public');
        $writes=[];
        DB::listen(function($event) use (&$writes){
            if (!preg_match('/^\s*select\b/i',$event->sql)) $writes[]=$event->sql;
        });
        $data=$this->read();
        foreach (['month_team','mixed_team'] as $course) {
            $mixed=$course==='mixed_team';
            $data=$this->send(compact('course')+['op'=>'start','version'=>$data['version']]);
            $this->assertCount($mixed?8:2,$data['office']['rows']);
            $this->assertArrayNotHasKey('answers',$data['office']['rows'][0]);
            $this->assertArrayNotHasKey('ready',$data['office']['rows'][0]);
            $submit=function($child,$step,$value=null,$status=200)use(&$data,$course){
                $stage=$step==='advance'?0:$data['office']['actions'][$step][0];
                $request=compact('course','child','step','stage')+[
                    'version'=>$data['version'],'op'=>'submit','period'=>'2026-07','values'=>$value===null?[]:[$value]];
                $answer=$this->send($request,$status);
                if ($status===200) {
                    $data=$answer;
                    $this->send($request,409);
                } else $this->assertSame($data['version'],$this->read()['version']);
            };
            $advance=fn()=>$submit('office','advance');
            $submit('p9','close',null,422);
            $submit('office','advance',null,422);
            if ($mixed) {
                $submit('p1','close',null,422);
                $submit('p4','calc',null,422);
                $submit('p3','cap','600',422);
                $submit('p4','hold');
                $submit('p3','track');
                $submit('p3','finalize',null,422);
                $submit('p2','renew','2026-07-01');
                $submit('p2','calc');
                $submit('p1','time','17:00');
                $submit('p1','close');
                $submit('p1','calc');
                $submit('p8','days','2026-07-04',422);
            } else {
                foreach (['p2','p1'] as $id) {
                    $submit($id,'close');
                    $submit($id,'calc');
                }
                $submit('p2','inspect','3',422);
                $submit('p2','days','2026-07-04');
                $submit('p2','recalc');
            }
            $ids=$mixed?['p8','p6','p1','p2','p5','p7']:['p2','p1'];
            $prepare=function($id) use($submit){
                $submit($id,'inspect','2');
                $submit($id,'finalize');
                $submit($id,'file',null,422);
            };
            foreach ($ids as $id) $prepare($id);
            $advance();
            if ($mixed) {
                $submit('p3','cap','4600',422);
                $submit('p3','cap','600');
                $prepare('p3');
                $ids[]='p3';
            }
            foreach ($ids as $id) $submit($id,'send',"J-{$id}.zip");
            $this->assertFalse($data['offices'][$course]['completed']);
            $resume=$this->send(compact('course')+['version'=>$data['version'],'op'=>'resume']);
            $this->assertSame($data['office'],$resume['office']);
            $advance();
            foreach ($ids as $id) $submit($id,'accept','2026-08-08');
            if ($mixed) {
                $advance();
                $submit('p5','back','R-05');
                $submit('p5','fix','0000000156');
                $submit('p5','recalc');
                $submit('p5','recheck','2');
                $submit('p5','refinal');
                $submit('p5','refile',null,422);
                $advance();
                $submit('p5','resend','R-p5.zip');
                $submit('p5','again','2026-09-15');
                $this->assertTrue($data['office']['rows'][3]['held']);
            } else {
                foreach ($ids as $id) $submit($id,'invoice');
                $advance();
                foreach ($ids as $id) $submit($id,'deliver','2026-08-10');
                $submit('p2','paid','1200');
                $advance();
                $submit('p1','notify','2026-09-16',422);
                $submit('p1','grant','9000');
                $submit('p2','grant','10800');
                $advance();
                foreach ($ids as $id) $submit($id,'notify','2026-09-16');
                $this->assertFalse($data['office']['finished']);
                $submit('p1','paid','1000');
            }
            $this->assertTrue($data['office']['finished']);
            $this->assertTrue($data['offices'][$course]['completed']);
            $this->assertFalse($data['catalog']['ordinary']['completed']);
        }
        $this->assertSame([],$writes);
        $this->assertSame([],Storage::disk('local')->allFiles());
        $this->assertSame([],Storage::disk('public')->allFiles());
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
        $this->actingAs($this->second);
        $this->assertFalse($this->read()['offices']['mixed_team']['completed']);
    }

    public function test_desk_checks_case_scope_inputs_and_effects_for_every_assignment(): void
    {
        Http::fake();
        Storage::fake('local');
        Storage::fake('public');
        $queries=[];
        DB::listen(function ($q) use (&$queries) {
            if (!preg_match('/^\s*select\b/i',$q->sql)) $queries[]=$q->sql;
        });
        $data=$this->read();
        $this->assertCount(22,$data['workshops']);
        $catalog=new \ReflectionMethod(PracticeDesk::class,'jobs');
        $count=0;
        foreach ($data['workshops'] as $key=>$definition) {
            $open=['op'=>'start','course'=>$key,'version'=>$data['version']];
            $data=$this->send($open);
            $this->send($open,409);
            $this->send(['op'=>'restart','confirmed'=>true,'course'=>$key,'version'=>$data['version']],422);
            $jobs=$catalog->invoke(null,$key);
            foreach (array_reverse($jobs,true) as $id=>[$name,$month,$deadline,$steps]) {
                foreach ($steps as $pos=>$spec) {
                    $row=collect($data['desk']['rows'])->firstWhere('id',$id);
                    $this->assertSame($pos,$row['pos']);
                    $this->assertSame($month,$row['month']);
                    $this->assertArrayNotHasKey('fields',$row['form']);
                    $this->assertSame(array_keys($spec['fields']),$row['form']['labels']);
                    $this->assertContains($spec['verb'],$row['form']['choices']);
                    $cmd=['op'=>'submit','course'=>$key,'child'=>$id,'stage'=>$spec['stage'],
                        'period'=>$month,'step'=>'item-'.$pos,'version'=>$data['version'],
                        'values'=>[$spec['verb'],...array_values($spec['fields'])]];
                    if ($pos===0) {
                        $this->send(['period'=>'1999-12']+$cmd,422);
                        $this->send(['stage'=>99]+$cmd,422);
                        $this->send(['child'=>'unknown']+$cmd,422);
                        $this->send(['step'=>'item-2']+$cmd,422);
                    }
                    $bad=$cmd;
                    $bad['values'][count($spec['fields'])]='';
                    $this->send($bad,422);
                    foreach (array_diff($row['form']['choices'],[$spec['verb']]) as $wrong) {
                        $this->send(['values'=>[$wrong,...array_values($spec['fields'])]]+$cmd,422);
                    }
                    $data=$this->send($cmd);
                    $count++;
                    $this->assertSame($spec['result'],collect($data['desk']['rows'])->firstWhere('id',$id)['status']);
                }
            }
            $this->assertTrue($data['desk']['finished']);
            $this->assertTrue($data['workshops'][$key]['completed']);
            $this->assertNull($data['lesson']);
            $this->assertNull($data['office']);
        }
        $this->assertSame(201,$count);
        $this->assertSame([], $queries);
        $this->assertSame([],Storage::disk('public')->allFiles());
        $this->assertSame([],Storage::disk('local')->allFiles());
        $this->assertCount(2,File::files($this->root));
        $this->actingAs($this->second);
        $this->assertFalse($this->read()['workshops']['portfolio']['completed']);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_critical_amounts_hold_points_and_import_rejections_are_independent_of_ui(): void
    {
        $method=new \ReflectionMethod(PracticeDesk::class,'jobs');
        $route=fn ($k)=>$method->invoke(null,$k)['a'][3];
        foreach (['bus_locked'=>[1,10500,1050,'確定を解除'],'bus_sent'=>[0,10000,1000,'取下げを依頼'],
            'bus_paid'=>[1,10500,1050,'過誤を申し立てる']] as $k=>[$units,$total,$fee,$decision]) {
            $steps=$route($k);
            $this->assertSame($decision,$steps[1]['verb']);
            $this->assertSame(10000+$units*500,$total);
            $this->assertContains("費用{$total}円　負担{$fee}円",array_column($steps,'result'));
            $this->assertContains((string)($total-$fee),array_column(array_column($steps,'fields'),'決定額（円）'));
        }
        foreach (['cap_missing'=>[2500,1000,0,1100],'cap_copy'=>[2500,1000,0],'cap_change'=>[2500,2100,0]] as $k=>$shares) {
            $s=$route($k);
            $bill=collect($s)->firstWhere('verb','訂正結果票を作成');
            $this->assertSame($shares,array_map('intval',array_values($bill['fields'])));
            $this->assertLessThanOrEqual(4600,array_sum($shares));
            $this->assertSame((string)array_sum($shares),end($s)['fields']['負担額合計（円）']);
        }
        $version=$this->read()['version'];
        $key='retry_send';
        $data=$this->send(['course'=>$key,'op'=>'start','version'=>$version]);
        foreach ($route($key) as $i=>$step) {
            $cmd=['course'=>$key,'op'=>'submit','stage'=>4,'child'=>'a','period'=>'2026-07','step'=>'item-'.$i,
                'values'=>[$step['verb'],...array_values($step['fields'])],'version'=>$data['version']];
            if ($step['kind']==='import') {
                foreach (['06-X1','07-V1','PDF',''] as $wrong) {
                    $this->send(['values'=>['選択した情報を取り込む',$wrong,'K11','K61','K41']]+$cmd,422);
                }
                $this->send(['values'=>['選択した情報を取り込む','07-V2','K11','K61','対象外']]+$cmd,422);
                $this->assertSame($data['version'],$this->read()['version']);
                $this->assertSame($data['desk'],$this->send(['course'=>$key,'op'=>'resume','version'=>$data['version']])['desk']);
                return;
            }
            $data=$this->send($cmd);
        }
        $this->fail('Missing import stage');
    }

    public function test_board_month_keeps_holds_separate_and_uses_the_current_stages_without_billing_writes(): void
    {
        $this->get('/manual')->assertOk()->assertInertia(fn ($page)=>$page->component('Manual')->has('stages',9));
        $this->get('/billing/my-experience')->assertOk()->assertInertia(fn ($page)=>$page->has('flowGuide.ui.stage_short',9));
        $writes=[];
        DB::listen(function($event) use (&$writes) {
            if (!preg_match('/^\s*select\b/i',$event->sql)) $writes[]=$event->sql;
        });
        Http::fake();
        $course='board_month';
        $data=$this->send(['op'=>'start','course'=>$course,'version'=>$this->read()['version']]);
        $this->assertSame(\App\Services\Billing\BillingFlow::STAGES,array_column($data['office']['flow'],'key'));
        $submit=function($stage,$step,$child='group',$values=[],$status=200)use(&$data,$course){
            $cmd=compact('course','child','stage','step','values')+['op'=>'submit','version'=>$data['version'],'period'=>'2026-11'];
            $answer=$this->send($cmd,$status);
            if ($status===200) $data=$answer;
        };
        $submit(2,'calc','group',[],422);
        $this->assertSame(2,$data['office']['flow'][2]['total']);
        $submit(1,'close');
        $submit(2,'calc');
        $submit(3,'household','group',['wait']);
        $submit(4,'finalize','group',['yes',''],422);
        $submit(4,'finalize','group',['yes','上限管理の確認待ち']);
        $this->assertTrue($data['office']['held']);
        $this->assertSame(0,$data['office']['flow'][3]['done']);
        $submit(4,'send','group',['2026-12-07','10月分.zip'],422);
        $submit(4,'send','group',['2026-12-07','11月分.zip']);
        $submit(5,'accept','c',['2026-12-08','accepted'],422);
        $submit(5,'accept','b',['2026-12-08','accepted']);
        $data=$this->send(['op'=>'resume','course'=>$course,'version'=>$this->read()['version']]);
        $this->assertSame(1,$data['office']['flow'][4]['done']);
        $submit(5,'accept','a',['2026-12-08','accepted']);
        $submit(6,'invoice');
        $submit(6,'deliver','group',['2026-12-11']);
        $submit(7,'paid','a',['604','2026-12-18'],422);
        $submit(8,'grant','a',['2027-01-15','13176']);
        $submit(9,'notify','group',['2027-01-18'],422);
        $submit(8,'grant','b',['2027-01-15','5436']);
        $submit(9,'notify','group',['2027-01-18']);
        $this->assertFalse($data['office']['finished']);
        $submit(7,'paid','a',['1464','2026-12-18']);
        $submit(7,'paid','b',['604','2026-12-18']);
        $this->assertTrue($data['office']['finished']);
        $this->assertSame([2,2,0,2,2,2,2,2,2],array_column($data['office']['flow'],'done'));
        $this->assertSame([],$writes);
        Http::assertNothingSent();
    }
}
