import {test} from 'node:test'
import assert from 'node:assert/strict'
import {cells,columns,taskLabel} from '../resources/js/billing/stageSheet.mjs'

const board={close_available:false,flow:Object.keys(columns).map(key=>({key,completed_ids:[]}))}
const repair=field=>({
  stage:'actual',key:'record:1:'+field,mode:'work',item:{field,kind:'fix'},
  title:'2026-12-03 '+(field==='check_in_time'?'来所':'退所')+'時刻が未入力',
})
const row={
  child_id:1,actual:{snapshot:[[{status:'attended'}]],issues:[{}]},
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
  const clean=cells({...row,lead:null,actual:{...row.actual,issues:[]}},'actual',board)
  assert.equal(clean[5].text,'開始日待ち')
  assert.equal(clean[2].tone,'ok')
  assert.equal(clean[4].tone,undefined)
  assert.equal(clean.some(c=>c.tasks),false)
})
