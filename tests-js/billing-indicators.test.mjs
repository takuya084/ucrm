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
