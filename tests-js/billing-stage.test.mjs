import {test} from 'node:test'
import assert from 'node:assert/strict'
import {cells,clockIndicator,columns,taskLabel,dailyRows,dayColumn} from '../resources/js/billing/stageSheet.mjs'

const board={close_available:false,flow:Object.keys(columns).map(key=>({key,completed_ids:[]}))}
const repair=field=>({
  stage:'actual',key:'record:1:'+field,mode:'work',item:{field,kind:'fix'},
  title:'2026-12-03 '+(field==='check_in_time'?'来所':'退所')+'時刻が未入力',
})
const row={
  child_id:1,actual:{snapshot:[[{status:'attended',check_in_time:'15:30:00',check_out_time:null}]],issues:[{}]},
  confirmed_days:[],role:{role:'unknown'},lead:repair('check_out_time'),
  steps:[{stage:'acceptance',key:'return:10',mode:'work',item:{kind:'fix'}}],
}
test('a missing checkout is never a missing arrival or a return',()=>{
  const sheet=cells(row,'actual',board)
  assert.equal(sheet[1].tone,'ok')
  assert.equal(sheet[1].tasks,undefined)
  assert.deepEqual(sheet[2].tasks,[row.lead])
  assert.equal(taskLabel(row.lead),'12/3 未入力')
  assert.deepEqual(cells(row,'acceptance',board)[2].tasks,row.steps)
  for(const stage of Object.keys(columns)){
    const list=cells(row,stage,board)
    assert.equal(list.length,columns[stage].length)
    assert.ok(list.every(cell=>!cell.tasks||cell.tasks.every(t=>t.stage===stage)))
  }
})
test('two times can need separate repairs, while a valid unclosed month only waits',()=>{
  const arrival=repair('check_in_time')
  const sheet=cells({...row,steps:[arrival]},'actual',board)
  assert.deepEqual(sheet[1].tasks,[arrival])
  assert.deepEqual(sheet[2].tasks,[row.lead])
  const clean=cells({...row,lead:null,actual:{snapshot:[[{status:'attended',check_in_time:'15:30',check_out_time:'17:30'}]],issues:[]}},'actual',board)
  assert.equal(clean[5].text,'開始日待ち')
  assert.equal(clean[2].tone,'ok')
  assert.equal(clean[4].tone,undefined)
  assert.equal(clean.some(c=>c.tasks),false)
})

test('one chronological table retains both checks and every field, without inventing attendance',()=>{
 const date='2026-12-03'
 const work=[
  {key:'missing:2026-12-05',missing:'2026-12-05'},
  ...['check_in_time','check_out_time'].map(field=>({record:4,field,key:'record:4:'+field})),
  {key:'guardian:'+date},{key:'transport:'+date+':pickup'},{key:'transport:'+date+':dropoff'},
  {key:'reservation:2026-12-04'},{key:'claim:3'},{key:'extension:'+date+':abc'}
 ]
 const actual={issues:[work[0]],snapshot:[[{date,id:4,status:'attended'},{date:'2026-12-01',id:2}]]}
 const input={...row,actual,work}
 const original=structuredClone(input)
 const days=dailyRows(input)
 assert.deepEqual(days.map(d=>d.date),['2026-12-01',date,'2026-12-04','2026-12-05'])
 assert.deepEqual(days[1].checks,work.slice(3,6))
 assert.deepEqual(days[1].problems,work.slice(1,3))
 assert.deepEqual(days[2].checks,[work[6]])
 assert.equal(days[2].missing,undefined)
 assert.equal(days[3].missing,work[0])
 assert.equal(days[3].record,null)
 assert.deepEqual(work.slice(0,5).map(dayColumn),[0,1,2,4,3])
 assert.equal(cells(input,'actual',board)[1].text,'未入力 1件')
 assert.deepEqual(input,original)
})
test('reference checks remain in exactly one stage, apart from submission and return cases',()=>{
 const refs=[['guardian','actual',4],['reservation','actual',3],['transport','actual',3],
  ['professional','calculation',1],['extension','calculation',1],['interoffice','cap',1]]
 const input={...row,reference_tasks:refs.map(([key,stage])=>({key:key+':2026-12-03',stage,mode:'work'}))}
 const seen=[]
 for(const stage of Object.keys(columns)){
  cells(input,stage,board).forEach((cell,i)=>{
   for(const t of cell.tasks||[])if(input.reference_tasks.includes(t))seen.push([t.key.split(':')[0],stage,i])
  })
 }
 assert.deepEqual(seen.sort(),refs.sort())
})

test('household checks and current findings outrank prior review history',()=>{
  const pending={...row,reviewed:true,household_pending:true,assessment_level:'unknown'}
  assert.equal(cells(pending,'cap',board)[0].text,'世帯の確認待ち')
  assert.equal(cells(pending,'submission',board)[1].text,'保留')
  // 記録済みの照合があっても、現在の判定が判定不能なら「確認済」にしない（照合履歴ではなく現在の未確認件数を出す）
  const current={...pending,household_pending:false,preflight:{level:'unknown',recorded:true,unverified:3,areas:{reduction:'unknown'}}}
  assert.equal(cells(current,'submission',board)[0].text,'未確認 3件')
  assert.notEqual(cells(current,'submission',board)[0].tone,'ok')
  assert.equal(cells({...current,preflight:{...current.preflight,level:'blocked'}},'submission',board)[0].text,'要修正')
  assert.equal(cells({...current,preflight:null},'submission',board)[0].text,'確認前')
  assert.equal(taskLabel({direct:'/edit',code:'nhif_decision_code_missing'}),'支給決定区分が未入力')
})

test('unchecked reductions and partner offices are never shown as no findings',()=>{
  const calc=r=>cells({...row,lead:null,steps:[],...r},'calculation',board)[1]
  assert.equal(calc({reduction_status:'unknown'}).text,'減算 未確認')
  assert.equal(calc({reduction_unready:true,reduction_status:'manual'}).text,'減算 未確認')
  assert.equal(calc({reduction_status:'automatic',preflight:{level:'unknown',unverified:1,areas:{reduction:'unknown'}}}).text,'減算 未確認')
  assert.equal(calc({reduction_status:'automatic',professional_alerts:1}).text,'加算 要確認')
  assert.equal(calc({reduction_status:'automatic',preflight:{level:'clear',unverified:0,areas:{reduction:'clear'}}}).tone,'ok')
  assert.equal(calc({}).text,'判定前')
  const cap=r=>cells({...row,lead:null,steps:[],...r},'cap',board)[1]
  assert.equal(cap({role:{role:'other'},interoffice_alerts:2}).text,'相違 2件')
  assert.equal(cap({role:{role:'other'}}).text,'照合前')
  assert.equal(cap({role:{role:'none'}}).text,'対象なし')
  for(const stage of Object.keys(columns))for(const cell of cells({...row,lead:null,steps:[],role:{role:'other'},reduction_status:'unknown'},stage,board))
    assert.notEqual(cell.text,'指摘なし')
})

test('a transport check reads as a short day and direction',()=>{
  assert.equal(taskLabel({key:'transport:2026-11-04:dropoff',title:'2026-11-04 送迎 送り 1件',item:{}}),'11/4 送り')
})

test('unresolved shared checks, amounts and readiness are never completion',()=>{
 const clean={...row,actual:{...row.actual,issues:[]},lead:null,steps:[],proxy_ready:true,guardian_paid:null}
 for(const level of ['unknown','review']){
  const check=cells({...clean,preflight:{level,recorded:true,unverified:0}},'submission',board)[0]
  assert.equal(check.text,level==='unknown'?'判定不能':'要確認')
  assert.notEqual(check.tone,'ok')
 }
 assert.equal(cells(clean,'guardian_payment',board)[1].text,'未記録')
 assert.equal(cells({...clean,guardian_paid:0},'guardian_payment',board)[1].text,'0円')
 assert.notEqual(cells(clean,'proxy',board)[1].tone,'ok')
 assert.equal(cells(clean,'actual',{...board,close_available:true})[5].text,'未締め')
})

test('clock values use attendance only, and missing records never imply valid clocks',()=>{
 const marks=(days,props={})=>cells({...row,lead:null,actual:{snapshot:[days],issues:[]},...props},'actual',board)
   .slice(1,3).map(cell=>clockIndicator(cell).symbol)
 const day={status:'attended',check_in_time:'15:30:00',check_out_time:'17:30'}
 assert.deepEqual(marks([day,{status:'absent'}]),['○','○'])
 assert.deepEqual(marks([day,{...day,check_in_time:'15:00',check_out_time:'17:45'}]),['○','○'])
 assert.deepEqual(marks([day,{...day,check_out_time:null}]),['○','×'])
 assert.deepEqual(marks([{...day,check_in_time:'99:00'}]),['×','○'])
 assert.deepEqual(marks([{status:'absent'}]),['—','—'])
 assert.deepEqual(marks([],{work:[{missing:true}]}),['—','—'])
 const mixed=cells({...row,lead:null,actual:{snapshot:[[{...day,date:'2026-07-01'}]],issues:[]},
   work:[{missing:'2026-07-02'},{missing:'2026-07-03'}]},'actual',board)
 assert.equal(mixed[0].text,'1日・未登録2日')
 for(const field of mixed.slice(1,3))assert.deepEqual(clockIndicator(field),{symbol:'○',label:'出席日すべて記録済み'})
 assert.deepEqual(marks([{status:'cancel',check_in_time:'10:00'}]),['×','—'])
 assert.deepEqual(marks([day],{lead:repair('check_out_time')}),['○','×'])
 assert.deepEqual(marks([{...day,check_in_time:null}, {...day,check_out_time:null}]),['×','×'])
})
test('delivered notices no longer offer creation',()=>{
 const after={flow:board.flow.map(stage=>({...stage,completed_ids:[1]}))}
 assert.deepEqual(cells({...row,proxy_ready:false},'proxy',after).map(c=>c.text),['記録済','交付済','配布済'])
})
test('an unfinished reservation setup is distinct from no linked service and from an outage',()=>{
 const label=review=>cells({...row,lead:null},'actual',{...board,reservation_review:review})[3].text
 assert.equal(label({configured:false}),'未連携')
 assert.equal(label({configured:false,setup_incomplete:true}),'設定要確認')
 assert.equal(label({configured:true,offline:1}),'接続異常')
 assert.equal(label({configured:true,failed:1}),'取得失敗')
})
