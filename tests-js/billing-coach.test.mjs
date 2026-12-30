import {test} from 'node:test'
import assert from 'node:assert/strict'
import {coach,prerequisite} from '../resources/js/billing/coach.mjs'
import {guardianState,conflicts,columns} from '../resources/js/billing/stageSheet.mjs'

const row={display_name:'架空児童',actual:{snapshot:[[]]},steps:[]}
const base={stage:{key:'actual',done:0,total:1},board:{close_available:true},rows:[row],group:{button:'実績を締める'}}
test('the guide teaches the selected stage and never submits on its own',()=>{
 for(const key of Object.keys(columns)){
  const tip=coach({...base,stage:{key,total:1,done:0},group:{button:'照合'}})
  assert.ok(tip.purpose&&tip.goal)
  assert.deepEqual(tip.action,{kind:'dock'})
 }
})
test('partial evidence, disputes and stale confirmations cannot be complete',()=>{
 const check=(...states)=>guardianState({guardian_days:states})
 assert.equal(check().text,'—')
 assert.equal(check('confirmed').tone,'ok')
 assert.equal(check('unconfirmed','confirmed').text,'残り1日')
 assert.equal(check('unconfirmed','unconfirmed').text,'未確認2日')
 assert.equal(check('confirmed','recheck_pending','disputed').text,'相違1日・再確認1日')
 assert.notEqual(check('unknown').tone,'ok')
})
test('non-attendance with time or rides requires source review before the next task',()=>{
 const day={status:'absent',date:'2026-11-06',check_in_time:'10:00',check_out_time:'12:00',pickup_done:true,dropoff_done:0}
 const input={...base,rows:[{...row,actual:{snapshot:[[day]]}}]}
 const original=structuredClone(input)
 assert.deepEqual(conflicts(day),['来所','退所','迎え'])
 assert.equal(coach(input).action.day,day)
 assert.deepEqual(input,original)
})
test('missing records take precedence over confirmation and selection is not an action',()=>{
 const pending={stage:'actual',key:'guardian:2026-11-01',title:'保護者確認'}
 const missing={stage:'actual',key:'missing:2026-11-02',title:'未登録'}
 assert.equal(coach({...base,rows:[{...row,steps:[pending,missing]}]}).action.task,missing)
 assert.equal(coach({...base,rows:[{...row,steps:[pending]}]}).action.task,pending)
 assert.equal(coach({...base,batch:true,selected:[],options:[]}).action,undefined)
 assert.equal(coach({...base,batch:true,selected:[row],options:['hold']}).action,undefined)
})

test('later stages follow this child, not the first incomplete stage of another household',()=>{
 const flow=Object.keys(columns).map(key=>({key,scope_ids:key==='cap'?[2]:[1,2],completed_ids:['actual','calculation'].includes(key)?[1,2]:[]}))
 const stage=key=>flow.find(s=>s.key===key)
 const a={child_id:1,display_name:'A'}, b={child_id:2,display_name:'B'}
 assert.equal(prerequisite(flow,stage('acceptance'),[b]).key,'cap')
 assert.equal(prerequisite(flow,stage('acceptance'),[b,a]).key,'submission')
 assert.equal(prerequisite(flow,stage('grant'),[a]).child,'A')
 const projection={...base,group:null,stage:stage('grant'),previous:prerequisite(flow,stage('grant'),[a])}
 assert.match(coach({...projection,stage:{...projection.stage,total:2,done:0}}).message,/未確定/)
 stage('submission').completed_ids=[1]
 assert.equal(prerequisite(flow,stage('guardian_payment'),[a]).key,'acceptance')
 stage('acceptance').completed_ids=[1]
 assert.equal(prerequisite(flow,stage('guardian_payment'),[a]).key,'guardian_invoice')
 assert.equal(prerequisite(flow,stage('grant'),[a]),null)
 assert.equal(prerequisite(flow,stage('proxy'),[a]).key,'grant')
 assert.equal(prerequisite(flow,stage('proxy'),[]),null)
})
test('payment waits never create a second action and calculation is not human verification',()=>{
 const waiting=coach({...base,stage:{key:'guardian_payment',total:1,done:0},group:null,board:{flow:[],agenda:{pending:[]}},work:{waiting:[{title:'入金待ち'}]},rows:[{...row,steps:[{stage:'guardian_payment',key:'payment',wait:true}]}]})
 assert.equal(waiting.action,undefined)
 const calc=coach({...base,stage:{key:'calculation',total:1,done:1},group:null})
 assert.match(calc.message,/計算済み/)
 assert.doesNotMatch(calc.message,/確認済|全員完了/)
 assert.equal(coach(base).button,null)
})

import {findingCount,matchingGroup,stageTotal} from '../resources/js/billing/coach.mjs'
test('stage counts distinguish occurrences, sibling decisions, outages and unique children',()=>{
 const day={scope:'day',count:4,children:[{id:1,task:{key:'guardian:2026-11-01'}},{id:2}]}
 const work={blocking:[{scope:'household',children:[{id:1},{id:3}],count:1}],advisory:[day,{scope:'external',count:200,children:[]}],waiting:[]}
 assert.equal(findingCount(day),'2名・4件')
 assert.equal(stageTotal(work),'工程全体　3種類・6件（対象 3名）')
 assert.equal(matchingGroup(work,{task:{child:1,key:'guardian:2026-11-01'}}),day)
 assert.equal(matchingGroup(work,{task:{child:2,key:'guardian:2026-11-01'}}),undefined)
})

import {changedColumns} from '../resources/js/billing/stageSheet.mjs'
test('save feedback compares the returned cells for just the requested children and month',()=>{
 const board=(completed=[])=>({
   month:'2026-11',
   flow:Object.keys(columns).map(key=>({key,completed_ids:completed})),
   rows:[1,2,3].map(child_id=>({...row,child_id,submitted:true,invoice_id:child_id,
     guardian_paid:completed.includes(child_id)?604:0,
     grant_amount:completed.includes(child_id)?5436:null,
     proxy_ready:true,
     steps:completed.includes(child_id)?[]:[{stage:'acceptance',key:'receipt',title:'受付結果が未記録'}]}))
 })
 const before=board(), after=board([1,2])
 assert.deepEqual([...changedColumns(before,after,'acceptance',[2])],[[2,[1]]])
 assert.deepEqual([...changedColumns(before,after,'grant',[1,3])],[[1,[1,2]]])
 assert.deepEqual([...changedColumns(before,after,'guardian_payment',[2,3])],[[2,[1]]])
 assert.deepEqual([...changedColumns(board([1,2]),after,'proxy',[1,2])],[])
 assert.deepEqual([...changedColumns(before,{...after,month:'2026-12'},'grant',[1,2])],[])
})
