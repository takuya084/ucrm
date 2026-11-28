import test from 'node:test'
import assert from 'node:assert/strict'
import {attendanceTimes, attendanceTime, planAttendanceTimePaste} from '../resources/js/lib/attendanceTimeClipboard.mjs'

test('attendance uses five minute choices and accepts Excel and fullwidth times without rounding', () => {
  assert.equal(attendanceTimes.length, 288)
  for (const raw of ['9:05','09:05:00','9:05:00','９：０５']) assert.equal(attendanceTime(raw),'09:05')
  for (const raw of ['', '未設定', '--:--']) assert.equal(attendanceTime(raw),'')
  for (const raw of ['24:00','23:59','15:03','09:05:01','9.05','9:5','-1:00']) assert.throws(()=>attendanceTime(raw))
  assert.equal(attendanceTime('14:31','14:31'),'14:31')
  assert.throws(()=>attendanceTime('14:31','14:32'))
})
test('two-column, multiple-child paste validates everything before changing any value', () => {
  const records=[['',''],['','']]
  const plan=planAttendanceTimePaste({text:'9:05\t17:35\r\n１０：１０\t18:00:00\r\n',start:{row:0,col:0},rows:2,read:(r,c)=>records[r][c]})
  assert.deepEqual(plan.map(x=>x.value),['09:05','17:35','10:10','18:00'])
  for(const text of ['09:05\t17:35\n10:03\t18:00','09:05\t17:35\n10:00','09:00\t10:00\t11:00','09:00\n10:00\n11:00']) {
    assert.throws(()=>planAttendanceTimePaste({text,start:{row:0,col:0},rows:2,read:(r,c)=>records[r][c]}))
    assert.deepEqual(records,[['',''],['','']])
  }
})
test('blank rectangular paste clears all target cells and last-column overflow is rejected',()=>{
  assert.deepEqual(planAttendanceTimePaste({text:'\t\n\t',start:{row:0,col:0},rows:2,read:()=> '12:00'}).map(x=>x.value),['','','',''])
  assert.throws(()=>planAttendanceTimePaste({text:'09:00\t10:00',start:{row:0,col:1},rows:2,read:()=>''}))
})
