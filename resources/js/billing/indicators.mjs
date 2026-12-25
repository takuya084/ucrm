// Display vocabulary only. Never infer approval from a completed calculation.
export const signs = {
  checked: '確認済み',
  entered: '入力済',
  fix: '要対応',
  waiting: '待機中',
  outside: '対象外',
}

export function presentation(text, stage, index) {
  if (text === '入力済') return {sign:'entered', label:text}
  if (text === '対象外' || text === '対象なし') return { sign:'outside', label:text }
  if (text === '保護者確認済み' || text === '照合済') return { sign:'checked', label:text }
  // Absence of data (—) and a pending household decision (―) do not imply exemption.
  if (text === '―') return { label:'判定前' }
  if (text === '—') return { label:index === 4 ? '記録なし' : '出席なし' }
  if (text === '済') {
    return { label:({calculation:'検査済', acceptance:'提出済', guardian_invoice:'配布済'})[stage] ?? text }
  }
  if (/待ち$/.test(text)) return { sign:'waiting', label:text }
  if (/要修正|未入力|相違|判定不能|再確認/.test(text)) return { sign:'fix', label:text }
  return { label:text }
}

// Transport task titles carry the count for a single child. The list has a separate aggregate.
export function groupTitle(item) {
  if (item.stage==='cap') return capTitle(item.title)
  return item.scope === 'day' && /^送迎 (迎え|送り) 1件$/.test(item.title)
    ? item.title.slice(0,-3) : item.title
}


export function capTitle(text) {
  return text.replace(/^上限管理[ 　]+/,'')
    .replace(/を送付済みとして記録$/, 'の送付記録')
    .replace(/を受領済みとして記録$/, 'の受領記録')
    .replace(/^管理結果を確認して請求へ反映$/, '管理結果を照合・反映')
}
