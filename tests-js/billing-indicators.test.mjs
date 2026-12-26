import { test } from 'node:test'
import assert from 'node:assert/strict'
import { presentation, groupTitle, capTitle } from '../resources/js/billing/indicators.mjs'

test('only reviewed evidence receives a check and missing data never implies exemption',()=>{
  assert.equal(presentation('保護者確認済み').sign,'checked')
  assert.equal(presentation('照合済').sign,'checked')
  assert.equal(presentation('入力済').sign,'entered')
  for(const text of ['未入力','未確認','判定不能','自動検査済','手動判定','判定前','計算済','確定済','0円','未記録','―','—']){
    assert.ok(!['checked','outside'].includes(presentation(text).sign))
  }
  assert.equal(presentation('対象なし').sign,'outside')
  assert.equal(presentation('世帯の確認待ち').sign,'waiting')
  assert.equal(presentation('相違2日').sign,'fix')
  assert.equal(presentation('済','acceptance').label,'提出済')
  assert.equal(presentation('済','guardian_invoice').label,'配布済')
})

test('compact labels preserve direction, counterparty, document and unfamiliar wording',()=>{
  assert.equal(groupTitle({title:'送迎 送り 1件',scope:'day'}),'送迎 送り')
  assert.equal(groupTitle({title:'送迎 迎え 3件',scope:'day'}),'送迎 迎え 3件')
  assert.equal(capTitle('上限管理 甲事業所 管理結果票を送付済みとして記録'),'甲事業所 管理結果票の送付記録')
  assert.equal(capTitle('要照合 0円'),'要照合 0円')
})

import { listedAtSource } from '../resources/js/billing/indicators.mjs'
test('a cap task can leave the summary only while the identical individual task remains visible',()=>{
  const task={key:'cap:list:5',month:'2026-07',due:'2026-08-03',title:'Aの一覧表',wait:true}
  const item={stage:'cap',scope:'partner',count:1,due:task.due,children:[{id:5,task}]}
  const visible=new Map([[5,[task]]])
  assert.equal(listedAtSource(item,visible),true)
  assert.equal(listedAtSource(item,new Map()),false)
  for(const change of [{blocks:true},{count:2},{action:{href:'/other'}},{due:'2026-08-04'},{scope:'household'}]){
    assert.equal(listedAtSource({...item,...change},visible),false)
  }
  for(const change of [{month:'2026-08'},{wait:false},{title:'Bの一覧表'},{mode:'action'}]){
    assert.equal(listedAtSource(item,new Map([[5,[{...task,...change}]]])),false)
  }
})

test('roster context cannot turn pending decisions into exemption or a submitted claim',async()=>{
 const {scopeLabel,signs}=await import('../resources/js/billing/indicators.mjs')
 assert.equal(new Set(Object.values(signs)).size,6)
 assert.equal(presentation('判定前').sign,'unknown')
 assert.equal(scopeLabel({role:{role:'none'}},'cap').kind,'outside')
 assert.equal(scopeLabel({role:{role:'none'},household_pending:true},'cap').kind,'unknown')
 assert.equal(scopeLabel({role:{role:'unknown'}},'cap').kind,'unknown')
 assert.equal(scopeLabel({role:{role:'self'}},'cap').kind,'waiting')
 assert.equal(scopeLabel({on_hold:true},'cap').kind,'waiting')
})
