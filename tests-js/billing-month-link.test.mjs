import {test} from 'node:test'
import assert from 'node:assert/strict'
import {monthLink} from '../resources/js/billing/monthLink.mjs'

const origin='https://month.example'
test('board highlights the original child, date and case without changing the destination',()=>{
  for(const path of ['daily-records','returns','error-claims','reservation-review','extension-support','reductions']){
    const url=new URL(monthLink('/billing/'+path+'?month=2026-11&child_id=2&case_id=88#return-88',origin))
    assert.equal(url.pathname, '/billing/'+path)
    assert.equal(url.hash,'#return-88')
    assert.deepEqual(Object.fromEntries(url.searchParams),{month:'2026-11',child_id:'2',case_id:'88',overview:'1'})
    assert.equal(monthLink(url.href,origin),url.href)
  }
})
test('external destinations, exports, actions and links without a month are untouched',()=>{
  for(const href of [null,'/billing/returns','/billing/returns/22?month=2026-07','/billing/error-claims/export?month=2026-07','https://else.example/billing/returns?month=2026-11']){
    assert.equal(monthLink(href,origin),href)
  }
})
