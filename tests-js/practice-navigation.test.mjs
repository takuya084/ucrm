import test from 'node:test'
import assert from 'node:assert/strict'
import {handoff,continueLabel,officeMessage} from '../resources/js/billing/practiceNavigation.mjs'
import {milestones} from '../resources/js/billing/practiceCases.mjs'

test('navigation never predicts a successful result before confirmation',()=>{
  for(const id of Object.keys(milestones)){
    assert.equal(handoff({id,review:false}),'')
    assert.equal(handoff({id,finished:true}),'')
    assert.doesNotMatch(continueLabel({id,next:id}),/undefined|振り返り|次へ/)
    assert.match(continueLabel({id}),/練習を終了する/)
    if(!['arrival','departure','attendance'].includes(id)){
      const note=handoff({id,review:true})
      assert.ok(note.length>0&&note.split('。').length<=4,id)
    }
  }
  assert.match(handoff({id:'close',review:true}),/実績.*基準.*計算/)
  assert.match(handoff({id:'prepare',review:true}),/送信.*控え/)
  assert.match(handoff({id:'receipt',key:'rejected',review:true}),/支払決定はまだ/)
  assert.doesNotMatch(handoff({id:'calculate',next:'review',review:true}),/上限額管理の要否/)
})

test('a handoff distinguishes one child from the whole office and both payment paths',()=>{
  function summary(last,done=[]){
    const row={name:'テスト',id:'a',done:[...done,last],status:'記録あり'}
    return officeMessage({rows:[row,{id:'b',done:[]}]},{},'a')
  }
  assert.match(summary('track'),/管理先.*ほかの児童/)
  assert.match(summary('hold'),/自治体/)
  assert.match(summary('notify'),/保護者の入金記録が残って/)
  assert.match(summary('notify',['paid']),/両方の入金/)
  assert.match(summary('again'),/支払決定を待ち/)
  assert.match(officeMessage({finished:true,key:'mixed_team'},{}),/審査待ち.*保留分/)
})
