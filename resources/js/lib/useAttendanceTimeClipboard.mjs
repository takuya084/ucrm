import {ref} from 'vue'
import {shiftRectangle, copyShiftRange} from './shiftClipboard.mjs'
import {planAttendanceTimePaste} from './attendanceTimeClipboard.mjs'

export function useAttendanceTimeClipboard({rows, read, write, save}) {
  const anchor = ref(null), end = ref(null), status = ref('')
  let extending = false
  const cell = event => {
    const el = event.target.closest?.('[data-attendance-time]')
    return el ? {row: Number(el.dataset.clipRow), col: Number(el.dataset.clipCol), el} : null
  }
  const selected = (row, col) => {
    if (!anchor.value) return false
    const r = shiftRectangle(anchor.value, end.value)
    return row >= r.top && row <= r.bottom && col >= r.left && col <= r.right
  }
  const focus = event => {
    const p = cell(event)
    if (p && !extending) {anchor.value = p; end.value = p}
  }
  const pointer = event => {
    const p = cell(event)
    if (!p) return
    if (event.shiftKey && anchor.value) {
      event.preventDefault(); extending = true; end.value = p; p.el.focus(); extending = false
    } else {anchor.value = p; end.value = p}
  }
  const copy = event => {
    const p = cell(event)
    if (!p || !event.clipboardData) return
    // Keep native copying for an explicitly selected substring in the input.
    const range = anchor.value ? shiftRectangle(anchor.value, end.value) : shiftRectangle(p)
    if (range.top === range.bottom && range.left === range.right && p.el.selectionEnd > p.el.selectionStart) return
    event.preventDefault()
    event.clipboardData.setData('text/plain', copyShiftRange(range, read))
    status.value = 'コピーしました。'
  }
  const paste = event => {
    const p = cell(event)
    if (!p || !event.clipboardData) return
    event.preventDefault()
    if (p.el.disabled || p.el.readOnly) return
    try {
      const rect = anchor.value ? shiftRectangle(anchor.value, end.value) : shiftRectangle(p)
      const changes = planAttendanceTimePaste({text: event.clipboardData.getData('text/plain'), start: {row: rect.top, col: rect.left}, rows: rows(), read})
      changes.forEach(c => write(c.row, c.col, c.value))
      p.el.value = read(p.row, p.col) || ''
      status.value = '貼り付けました。'
      save()
    } catch (error) {status.value = error.message; window.alert(error.message)}
  }
  const keydown = event => {
    const p = cell(event)
    if (!p) return
    if (event.shiftKey && ['ArrowUp','ArrowDown','ArrowLeft','ArrowRight'].includes(event.key)) {
      event.preventDefault()
      if (!anchor.value) anchor.value = p
      const next = {...(end.value || p)}
      next.row = Math.max(0, Math.min(rows() - 1, next.row + (event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0)))
      next.col = Math.max(0, Math.min(1, next.col + (event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0)))
      end.value = next
    }
    if (event.key === 'Escape') {anchor.value = p; end.value = p; status.value = ''}
  }
  const reset = () => {anchor.value = null; end.value = null; status.value = ''}
  return {selected, status, focus, pointer, copy, paste, keydown, reset}
}
