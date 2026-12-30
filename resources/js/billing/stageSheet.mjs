import {capTitle} from './indicators.mjs'

// Display only. Task eligibility, completion and order come from the server.
export const columns = {
  actual: ['実績登録日数','来所','退所','予約・送迎','保護者確認','実績締め'],
  calculation: ['実績締め','加算・減算','計算条件','計算結果'],
  cap: ['管理事業所','他事業所との照合','書類・管理結果'],
  submission: ['総合チェック','確定','提出・送信'],
  acceptance: ['提出','受付結果','返戻・再請求','過誤申立'],
  guardian_invoice: ['受付結果','請求書','配布記録'],
  guardian_payment: ['請求額','入金額','過入金・訂正'],
  grant: ['国保連への請求','入金額','入金記録'],
  proxy: ['国保連の入金','通知書','配布記録'],
}
export const actionStage = {close:'actual',calculate:'calculation',prepare:'submission',send:'submission',
  invoice:'guardian_invoice',deliver:'guardian_invoice',payment:'guardian_payment',grant:'grant',proxy:'proxy',release:'actual'}

const ok = (text='済')=>({text,tone:'ok'})
const note = (text='対象なし')=>({text})
const wait = text=>({text,tone:'wait'})
const yen = n=>n==null?'未記録':Number(n).toLocaleString('ja-JP')+'円'
function column(stage,t) {
  const type=t.key.split(':')[0]
  if(type==='cap'&&t.item?.target==='role'&&!t.item.href)return 0
  if(type==='record')return dayColumn(t.item)
  if(type==='issue')return {calculation:2,cap:0,submission:0,acceptance:1}[stage]??0
  return ({missing:0,changed:5,opening:5,held:5,guardian:4,reservation:3,transport:3,
    reduction:1,professional:1,extension:1,cap:2,interoffice:1,preflight:0,
    receipt:1,return:2,claim:3,payment:1,overpayment:2,correction:2,grant:2})[type]??0
}
// 確認していないものを「指摘なし」「確認済」と表示しない。判定はサーバーの値（減算の判定・他事業所との相違・総合チェック）をそのまま使う。
function adjustments(row){
  if(row.reduction_unready||row.reduction_status==='unknown')return wait('減算 未確認')
  if(row.preflight?.areas?.reduction==='blocked')return wait('減算 要修正')
  if(['review','unknown'].includes(row.preflight?.areas?.reduction))return wait('減算 未確認')
  if(row.professional_alerts||row.extension_alerts)return wait('加算 要確認')
  return row.reduction_status==='automatic'?ok('自動検査済'):row.reduction_status==='manual'?ok('手動判定'):note('判定前')
}
function partners(row,complete){
  if(row.interoffice_alerts)return wait('相違 '+row.interoffice_alerts+'件')
  if(row.role.role==='unknown')return wait('未確認')
  if(!['self','other'].includes(row.role.role))return note('対象なし')
  return complete?ok('照合済'):wait('照合前')
}
function overall(row){
  const check=row.preflight
  if(!check)return wait('確認前')
  if(check.level==='blocked')return wait('要修正')
  const total=check.items ? Object.keys(check.items).length : check.unverified
  if(total)return wait('未確認 '+total+'件')
  if(check.level==='unknown')return wait('判定不能')
  if(check.level!=='clear')return wait('要確認')
  return ok('自動検査済')
}
export function stageTasks(row,stage){
  return [row.lead,...row.steps,...(row.reference_tasks||[])].filter(t=>t?.stage===stage)
}
export function guardianState(row){
 const values=Object.values(row.guardian_days??{})
 const missing=values.filter(s=>s==='unconfirmed').length
 const changed=values.filter(s=>s==='recheck_pending').length
 const disputes=values.filter(s=>s==='disputed').length
 if(!values.length)return note('—')
 if(values.every(s=>s==='confirmed'))return ok('保護者確認済み')
 const pending=[disputes&&('相違'+disputes+'日'),changed&&('再確認'+changed+'日'),
   missing&&((missing===values.length?'未確認':'残り')+missing+'日')].filter(Boolean)
 return wait(pending.join('・')||'判定不能')
}
export function conflicts(day){
 if(!day||!['absent','absent_notice','cancel'].includes(day.status))return []
 return [['check_in_time','来所'],['check_out_time','退所'],['pickup_done','迎え'],['dropoff_done','送り']]
   .filter(([k])=>day[k]&&day[k]!=='0').map(([,name])=>name)
}
// Check each field independently across all attended dates. Times belong in the day sheet.
function clockSummary(days,field,missing){
  const attended=days.filter(d=>d.status==='attended')
  if(!attended.length)return missing?wait('出欠登録後'):note('—')
  const times=attended.map(d=>d[field])
  const empty=times.filter(v=>!v).length
  if(empty)return wait('未入力 '+empty+'件')
  if(times.some(t=>!/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/.test(t)))return wait('要修正')
  return ok('出席日すべて記録済み')
}
// A record task can signal a bad time even when the field is populated.
export function clockIndicator(cell){
  if(cell.conflict||cell.tasks?.some(t=>t.key.startsWith('record:')))
    return {symbol:'×',label:cell.conflict?'出欠と時刻の不一致':cell.tone==='wait'?cell.text:'要修正'}
  if(cell.text==='—'||cell.text==='出欠登録後')return {symbol:'—',label:cell.text==='—'?'対象なし':cell.text}
  if(cell.tone==='wait')return {symbol:'×',label:cell.text}
  if(cell.tone==='ok'||cell.text==='記録済'||/^\d{2}:\d{2}(〜\d{2}:\d{2})?$/.test(cell.text))
    return {symbol:'○',label:'出席日すべて記録済み'}
  return {symbol:'—',label:cell.text||'判定前'}
}
export function cells(row,stage,board){
  const done=key=>board.flow.find(s=>s.key===key).completed_ids.includes(row.child_id)
  const days=row.actual.snapshot[0]
  const missing=new Set(row.work?.filter(w=>w.missing).map(w=>w.missing)).size
  const registered=new Set(days.map(day=>day.date)).size
  const closed=done('actual')?ok('締め済'):wait('未締め')
  const receipt=done('acceptance')?ok('受付済'):wait(row.submitted?'要照合':'未提出')
  const grant=done('grant')?ok('記録済'):wait('記録前')
  const issued=row.invoice_id
  const entries={
    actual:()=>[
      missing?wait(registered+'日・未登録'+missing+'日'):registered?note(registered+'日'):note('記録なし'),clockSummary(days,'check_in_time',missing),clockSummary(days,'check_out_time',missing),
      row.finalized?note('確定済'):board.reservation_review?.offline?wait('接続異常'):board.reservation_review?.failed?wait('取得失敗'):board.reservation_review?.setup_incomplete?wait('設定要確認'):board.reservation_review?.configured===false&&!row.reservation_unchecked?note('未連携'):row.reservation_unchecked||!board.reservation_review?.configured?note('未照合'):note('指摘なし'),
      guardianState(row),
      row.on_hold?wait('保留'):row.state==='no_claim'?note('対象外'):done('actual')?closed:
        row.actual.changed?wait('再確認が必要'):row.returned?wait('原請求の照合待ち'):row.actual.issues.length?wait('要修正'):!board.close_available?wait('開始日待ち'):wait('未締め')],
    calculation:()=>[closed,adjustments(row),done('calculation')?ok():note('計算時に検査'),done(stage)?ok(yen(row.total_amount)):wait(done('actual')?'計算前':'締め待ち')],
    cap:()=>[row.role.role==='unknown'?wait('設定前'):note(({self:'自事業所',other:board.external_facilities?.find(f=>f.id===row.role.manager_id)?.name||'他事業所'})[row.role.role]||'管理なし'),partners(row,done(stage)),done(stage)?ok('完了'):wait(done('calculation')?'要確認':'計算待ち')],
    submission:()=>[row.finalized?note('確定済'):overall(row),row.finalized?ok('確定済'):wait('未確定'),row.submitted?ok('送信済'):wait(row.finalized?'送信前':'確定待ち')],
    acceptance:()=>[row.submitted?ok():note('提出記録なし'),receipt,note(),note()],
    guardian_invoice:()=>[receipt,issued?ok(yen(row.guardian_total)):note('作成前'),done(stage)?ok():note(issued?'配布前':'作成待ち')],
    guardian_payment:()=>[issued?note(yen(row.guardian_total)):note('請求書作成前'),done(stage)&&row.guardian_paid!=null?ok(yen(row.guardian_paid)):note(yen(row.guardian_paid)),row.invoice_correction?.closed?ok('精算済'):note()],
    grant:()=>[row.calculated||row.finalized||row.submitted?note((row.submitted?'送信済の明細':row.finalized?'確定額':'計算額')+' '+yen(row.insurance)):note('計算前'),note(yen(row.grant_amount)),grant],
    proxy:()=>[grant,done(stage)?ok('交付済'):row.proxy_ready?note('作成可'):note('入金待ち'),done(stage)?ok('配布済'):note('記録前')],
  }[stage]()
  if(row.household_pending){
    if(stage==='cap')entries.splice(0,3,
      row.role.role==='unknown'?wait(row.household_status==='managed'?'管理事業所の確認待ち':'世帯の確認待ち'):entries[0],
      note('―'),
      row.household_status==='managed'?wait('世帯の調整待ち'):note('―'))
    if(stage==='submission')entries.splice(0,3,wait('上限管理待ち'),wait('保留'),note('―'))
  }
  if(stage==='actual'){
    for(const day of days){
      for(const field of conflicts(day)){
        const i=field==='来所'?1:field==='退所'?2:3
        entries[i]=wait('× '+field+'の照合')
        entries[i].conflict=day
      }
    }
  }
  for(const task of stageTasks(row,stage)){
    if(task.mode==='action'||task.key==='opening'||task.code==='nhif_household_pending')continue
    const i=column(stage,task)
    const cell=entries[i]
    if(!cell.tasks)cell.tasks=[]
    cell.tasks.push(task)
  }
  return entries
}
export function taskLabel(task){
  if(task.direct)return task.code==='nhif_decision_code_missing'?'支給決定区分が未入力':'支給決定区分を照合'
  if(task.mode==='issue'&&task.short)return task.short
  if(task.key==='preflight')return '照合する'
  const day=task.title.match(/\d{4}-(\d\d)-(\d\d)/)
  const shortDay=day?Number(day[1])+'/'+Number(day[2]):''
  if(task.key.startsWith('guardian:'))return shortDay+(task.item.blocking?' 相違':'')
  if(task.key==='overpayment')return '入金記録が請求額を'+task.item.title.split(' ').at(-1)+'超えています。'
  if(task.key.startsWith('record:'))return shortDay+' '+task.title.replace(/^.*時刻が未入力$/, '未入力').replace(day?.[0],'').trim()
  if(task.key.startsWith('missing:'))return shortDay+' 未登録'
  if(task.key.startsWith('transport:')&&day)return shortDay+' '+task.title.replace(day[0],'').replace(/^\s*送迎\s*/,'').replace(/\s*1件$/,'').trim()
  if(['preflight','payment','grant'].includes(task.key))return task.button
  if(task.key==='held')return '保留理由'
  if(task.key==='receipt')return '結果を照合'
  return task.stage==='cap'?capTitle(task.title):task.title
}

// Only a server finding may introduce an unregistered day. A booking does
// not imply attendance, nor is a missing date a synthetic UsageRecord.
export function dailyRows(row) {
  const days=new Map()
  const ensure=date=>{
    if(!days.has(date))days.set(date,{date,records:[],checks:[],problems:[]})
    return days.get(date)
  }
  for(const record of row.actual.snapshot[0])ensure(record.date).records.push(record)
  for(const item of row.work){
    if(item.missing)ensure(item.missing).missing=item
    if(item.record){
      const record=row.actual.snapshot[0].find(r=>r.id===item.record)
      if(record)ensure(record.date).problems.push(item)
    }
    const [type,date]=item.key.split(':')
    if(['guardian','reservation','transport'].includes(type)&&/^\d{4}-\d\d-\d\d$/.test(date))ensure(date).checks.push(item)
  }
  return [...days.values()].sort((a,b)=>a.date.localeCompare(b.date)).flatMap(day=>
    (day.records.length?day.records:[null]).map((record,i)=>({
      date:day.date,record,missing:day.missing,checks:i?[]:day.checks,
      problems:day.problems.filter(w=>w.record===record?.id)
    })))
}
export function dayColumn(item){
  if(item.record||item.field)return item.field==='check_out_time'?2:1
  if(item.missing)return 0
  return item.key.startsWith('guardian:')?4:3
}

// Compare only the submitted rows, using the two server projections. Never
// treat a disappeared task, a hidden row or an attempted write as completion.
export function changedColumns(before, after, stage, ids) {
  const changed = new Map()
  if (before.month !== after.month) return changed
  const previous = new Map(before.rows.map(row=>[row.child_id,row]))
  const targets = new Set(ids)
  const signature = cell => JSON.stringify([cell.text,cell.tone,cell.tasks?.map(t=>[t.key,t.title,t.wait])])
  for (const row of after.rows) {
    const old = previous.get(row.child_id)
    if (!old || !targets.has(row.child_id)) continue
    const prior = cells(old,stage,before).map(signature)
    const diff = cells(row,stage,after).flatMap((cell,i)=>signature(cell)===prior[i]?[]:[i])
    if (diff.length) changed.set(row.child_id,diff)
  }
  return changed
}
