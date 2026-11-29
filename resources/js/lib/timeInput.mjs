export function timeChoices(step = 5) {
  return Array.from({length: Math.ceil(1440 / step)}, (_, i) =>
    `${String(Math.floor(i * step / 60)).padStart(2, '0')}:${String(i * step % 60).padStart(2, '0')}`)
}
export function displayTime(raw) {
  const value = String(raw ?? '').trim().normalize('NFKC')
  const match = value.match(/^(\d{1,2}):([0-5]\d)(?::00)?$/)
  return match && Number(match[1]) < 24 ? `${match[1].padStart(2, '0')}:${match[2]}` : value
}
export function parseTime(raw, {choices = timeChoices(), existing = '', message = '候補にある時刻を指定してください。変更していません。'} = {}) {
  if (['', '未設定', '--:--', '―', '—'].includes(String(raw ?? '').trim())) return ''
  const value = displayTime(raw)
  if (/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value) && (choices.includes(value) || value === displayTime(existing))) return value
  throw new Error(message)
}
