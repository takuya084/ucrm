import {parseShiftTsv} from './shiftClipboard.mjs'

export const attendanceTimes = Array.from({length: 288}, (_, i) =>
  `${String(Math.floor(i / 12)).padStart(2, '0')}:${String(i % 12 * 5).padStart(2, '0')}`)
const allowed = new Set(attendanceTimes)

export function attendanceTime(raw, existing = '') {
  let value = String(raw).trim().normalize('NFKC')
  if (['', '未設定', '--:--'].includes(value)) return ''
  if (/^\d{1,2}:\d{2}(?::00)?$/.test(value)) value = value.slice(0, value.length > 5 ? -3 : undefined).padStart(5, '0')
  if (allowed.has(value) || (value === existing && /^([01]\d|2[0-3]):[0-5]\d$/.test(value))) return value
  throw new Error('時刻は00:00〜23:55の5分刻みで指定してください。変更していません。')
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
