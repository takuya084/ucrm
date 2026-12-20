import test from 'node:test'
import assert from 'node:assert/strict'
import {prompts,takeaways} from '../resources/js/billing/practicePrompts.mjs'

test('each distinct exercise separates the decision, action, impact and optional support',()=>{
  assert.equal(Object.keys(prompts).length,30)
  for(const [id,p] of Object.entries(prompts)){
    const parts=['status','open','task','rule','effect','after','tip'].map(k=>p[k]?.trim())
    assert.ok(parts.every(Boolean),id)
    assert.equal(new Set(parts).size,parts.length,id)
    assert.match(p.task,/ください。$/,id)
    assert.doesNotMatch(p.rule+p.task,/ヒント|ガイドを開|探します|青木|白井|2026-|\d{2}:\d{2}/,id)
  }
  assert.equal(Object.keys(takeaways).length,15)
  assert.equal(new Set(Object.values(takeaways)).size,15)
})

import {cases,milestones} from '../resources/js/billing/practiceCases.mjs'

test('all original courses have a case, resolution condition and handoff',()=>{
  assert.deepEqual(Object.keys(cases).sort(),Object.keys(takeaways).sort())
  for(const parts of Object.values(cases)){
    assert.equal(parts.length,3)
    assert.ok(parts.every(text=>text.trim().length>0))
    assert.match(parts[2],/[1-9]/)
  }
  assert.deepEqual(Object.keys(milestones).sort(),Object.keys(prompts).sort())
  assert.match(prompts.sent.task,/電子請求.*送信日.*ファイル名/)
  assert.match(prompts.cap_result.task,/星の家.*利用者負担上限額管理結果票/)
  assert.doesNotMatch(JSON.stringify(prompts),/教材の設定|練習用の請求書|作成しかなければ/)
})
