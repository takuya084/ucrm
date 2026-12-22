import {test} from 'node:test'
import assert from 'node:assert/strict'
import {coach} from '../resources/js/billing/coach.mjs'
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
