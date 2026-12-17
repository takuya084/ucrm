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
