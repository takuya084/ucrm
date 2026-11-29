import {parseShiftTsv} from './shiftClipboard.mjs'

import {timeChoices, parseTime} from './timeInput.mjs'
export const attendanceTimes = timeChoices(5)
export function attendanceTime(raw, existing = '') {
  return parseTime(raw, {choices: attendanceTimes, existing, message: '時刻は00:00〜23:55の5分刻みで指定してください。変更していません。'})
}

export function planAttendanceTimePaste({text, start, rows, read}) {
  const cells = parseShiftTsv(text)
  if (start.row < 0 || start.col < 0 || start.row + cells.length > rows || start.col + cells[0].length > 2) {
    throw new Error('貼り付ける範囲が利用時間の欄からはみ出します。変更していません。')
  }
  return cells.flatMap((line, ri) => line.map((raw, ci) => {
    const row = start.row + ri, col = start.col + ci
    try { return {row, col, value: attendanceTime(raw, read(row, col))} }
    catch (error) { throw new Error(`${ri + 1}行${ci + 1}列目：${error.message}`) }
  }))
}
