import { test } from 'node:test'
import assert from 'node:assert/strict'
import { acknowledgement, currentWork, monthTasks } from '../resources/js/billing/boardSummary.mjs'
import { legend, presentation } from '../resources/js/billing/indicators.mjs'

test('3 individual plus 14 shared findings give 17 per child and 20 per pair',()=>{
  const row=id=>({preflight:{unverified:3,items:{
    ...Object.fromEntries(Array.from({length:13},(_,i)=>['reduction:houday:'+i,'reduction'])),
    reservation:'reservation',...Object.fromEntries([0,1,2].map(i=>['child:'+id+':'+i,i===2?'reduction':'actual']))
  }}})
  assert.equal(acknowledgement([row(4)]).total,17)
  const review=acknowledgement([row(4),row(7)])
  assert.deepEqual(review.parts,{local:6,office:13,system:1})
  assert.equal(review.total,20)
  assert.deepEqual(review.areas.reduction,{total:15,shared:13})
  assert.deepEqual(acknowledgement([row(4)]).areas.reduction,{total:14,shared:13})
})

test('registration and a human review are different from a broken connection',()=>{
  assert.equal(new Set(Object.values(legend)).size,8)
  assert.equal(presentation('要確認').sign,'human')
  assert.equal(presentation('取得失敗').sign,'system')
  const work={blocking:[1],advisory:[{group:'common:reservation'},{group:'other'}]}
  assert.deepEqual(currentWork(work,{configured:false}),{blocking:[1],advisory:[{group:'other'}]})
  for(const review of [{configured:true},{configured:false,offline:1},{configured:false,unchecked:1}]){
    assert.equal(currentWork(work,review),work)
  }
})

test('a monthly shortcut preserves each date and never folds a dispute into an ordinary check',()=>{
  const tasks=[1,2,3].map(n=>({key:'guardian:2026-07-0'+n,item:{href:'/billing/daily-records?child_id=4&review_day='+n,blocking:n===3}}))
  const groups=monthTasks({tasks})
  assert.equal(groups.length,2)
  assert.deepEqual(groups[0].days,tasks.slice(0,2))
  assert.equal(groups[1].summary,'相違1日')
  assert.equal(monthTasks({tasks:tasks.slice(0,2),text:'未確認2日'})[0].summary,'未確認2日')
  assert.equal(tasks[0].days,undefined)
})
