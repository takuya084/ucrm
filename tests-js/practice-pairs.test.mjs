import test from 'node:test'
import assert from 'node:assert/strict'
import {pairFor} from '../resources/js/billing/practicePairs.mjs'

test('only a unique full document entry can be paired across row order changes',()=>{
  const a=['7/3','出席','14:30'], b=['7/4','出席','14:30']
  const guide={points:[['7/3',[[...a]],['7/3','未入力'],[0]]]}
  const paper=rows=>['原簿',[],rows]
  assert.deepEqual(pairFor(guide,paper([b,a]),0).source,[a])
  for(const rows of [[],[b],[a,a],[['7/3','欠席','14:30']],[a.slice(0,2)]])
    assert.equal(pairFor(guide,paper(rows),0),null)
  assert.equal(pairFor(guide,paper([a]),9),null)
  assert.equal(pairFor(null,null,0),null)
})
