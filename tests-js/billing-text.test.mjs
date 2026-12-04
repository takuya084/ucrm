import test from 'node:test'
import assert from 'node:assert/strict'
import {billingText} from '../resources/js/billing/text.js'
test('billing copy interpolates concrete values without evaluating HTML or exposing missing internal keys',()=>{
 const guide={ui:{check_record:'記録内容を確認',comparison:'請求額{before}円 ／ 入金済み{paid}円',note:'内容：{value}'}}
 assert.equal(billingText(guide,'comparison',{before:4600,paid:2000}),'請求額4600円 ／ 入金済み2000円')
 assert.equal(billingText(guide,'internal_missing_code'),'記録内容を確認')
 assert.equal(billingText(guide,'comparison',{before:0}),'請求額0円 ／ 入金済み記録内容を確認円')
 assert.equal(billingText(guide,'note',{value:'<img src=x onerror=alert(1)>'}),'内容：<img src=x onerror=alert(1)>')
 assert.equal(billingText(undefined,'internal_missing_code'),'')
})
