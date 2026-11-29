import test from 'node:test'
import assert from 'node:assert/strict'
import {timeChoices,displayTime,parseTime} from '../resources/js/lib/timeInput.mjs'
test('common time input keeps minute precision and rejects invalid or out of range values without rounding',()=>{
 assert.equal(timeChoices(1).length,1440);assert.equal(timeChoices(5).length,288)
 assert.equal(parseTime('９：３１：００',{choices:timeChoices(1)}),'09:31')
 assert.equal(displayTime('9:05:00'),'09:05');assert.equal(parseTime('14:31',{existing:'14:31'}),'14:31')
 for(const value of ['24:00','09:61','9:3','09:31:01','09:31'])assert.throws(()=>parseTime(value))
 const shift=timeChoices(15).filter(t=>t>='06:00'&&t<='22:45')
 assert.equal(parseTime('９：１５',{choices:shift}),'09:15')
 for(const value of ['05:45','23:00','09:05'])assert.throws(()=>parseTime(value,{choices:shift}))
})
