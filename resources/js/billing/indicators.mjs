// Display vocabulary only. Never infer approval from a completed calculation.
export const signs = {
  checked: '確認済み',
  entered: '入力済',
  unknown: '未判定',
  fix: '要対応',
  waiting: '待機中',
  outside: '対象外',
}

export const legend={...signs,human:'要確認',system:'連携異常'}

export function presentation(text, stage, index) {
  if (text === '入力済') return {sign:'entered', label:text}
  if (text === '対象外' || text === '対象なし') return { sign:'outside', label:text }
  if (text === '保護者確認済み' || text === '照合済') return { sign:'checked', label:text }
  // Absence of data (—) and a pending household decision (―) do not imply exemption.
  if (['―','判定前','未判定'].includes(text)) return { sign:'unknown', label:text==='―'?'判定前':text }
  if (text === '—') return { label:index === 4 ? '記録なし' : '出席なし' }
  if (text === '済') {
    return { label:({calculation:'検査済', acceptance:'提出済', guardian_invoice:'配布済'})[stage] ?? text }
  }
  if (/接続異常|取得失敗|同期不備/.test(text)) return {sign:'system',label:text}
  if (/未確認|要確認|未照合/.test(text)) return {sign:'human',label:text}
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

// Deduplicate only one-to-one cap tasks with an equivalent visible destination.
// Never collapse a blocker, another month's work or a separate shared action.
export function listedAtSource(item, visible) {
  if (item.stage!=='cap' || item.scope!=='partner' || item.blocks || item.count!==1
    || item.children.length!==1 || item.action?.href || item.action?.household) return false
  const {id,task}=item.children[0]
  if (!task?.key?.startsWith('cap:')) return false
  return !!visible?.get(id)?.some(t=>t.key===task.key && t.title===task.title &&
    t.month===task.month && t.due===item.due && !!t.wait===!!task.wait &&
    t.mode!=='action' && t.mode!=='issue' && t.code!=='nhif_household_pending')
}

// Description only. Never add a row to the stage's scope or authorize an action.
export function scopeLabel(row,stage){
  if(row.on_hold)return {kind:'waiting',text:'保留中'}
  if(row.state==='no_claim')return {kind:'outside',text:'請求なし'}
  if(stage==='cap'){
    if(row.household_pending||!row.role?.role||row.role.role==='unknown')return {kind:'unknown',text:'未判定'}
    if(row.role.role==='none')return {kind:'outside',text:'対象外'}
    return {kind:'waiting',text:'前の工程待ち'}
  }
  return {kind:'outside',text:'対象外'}
}

export const phrases=title=>title.split(/(?=の確認|の計算|への請求|の入金|・締め|・提出|通知)/)
