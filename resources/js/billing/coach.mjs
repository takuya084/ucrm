import {stageTasks,conflicts} from './stageSheet.mjs'

// Read-only projection. The agenda, the stage scope and the submitted
// tokens stay authoritative. No advice can enable an operation.
const lessons={
 actual:['請求する日と時間を決めるため、出欠・時刻・送迎を原簿と比べます。','原簿と一致した対象者の実績を締める'],
 calculation:['支援記録から基本報酬と加算・減算を計算します。計算後も原簿との確認は必要です。','計算結果を支給決定と算定根拠に照らして確認する'],
 cap:['複数の利用先を合わせた負担が上限を超えないよう調整します。','管理先と対象を確認し、必要な書類の授受と配分を記録する'],
 submission:['請求内容を確定し、国保連へ提出するデータを作ります。','外部での送信後に送信を記録する。ファイル作成だけでは未送信です'],
 acceptance:['提出した請求が受け付けられたか通知と照合します。','受付結果を記録し、返戻があれば理由と再提出結果を確認する'],
 guardian_invoice:['ご家庭に請求する利用者負担額と内訳を確認します。','請求書を作成し、渡した分の配布を記録する'],
 guardian_payment:['請求額と実際の受取額を照合します。','入金日と累計額を記録し、不足や過入金の処理を確認する'],
 grant:['国保連からの給付費を支払通知と照合します。','振込日と実額を記録し、請求額との差を確認する'],
 proxy:['事業所が代理で受け取った額をご家庭に知らせます。','受領額を確認し、通知書の交付を記録する']
}
// Follow this child's last verified milestone. Never use the first
// incomplete stage for the entire month as another child's prerequisite.
export function prerequisite(flow,stage,rows){
 const map=new Map(flow.map(s=>[s.key,s]))
 const open=(r,k)=>map.get(k)?.scope_ids.includes(r.child_id)&&!map.get(k).completed_ids.includes(r.child_id)
 const paths={
  actual:[],calculation:['actual'],cap:['actual','calculation'],
  submission:['actual','calculation','cap'],
  acceptance:['actual','calculation','cap','submission'],
  guardian_invoice:['actual','calculation','cap','submission','acceptance'],
  guardian_payment:['actual','calculation','cap','submission','acceptance','guardian_invoice'],
  grant:['actual','calculation','cap','submission','acceptance'],
  proxy:['actual','calculation','cap','submission','acceptance','grant']
 }
 const path=paths[stage.key]||[]
 const candidates=[]
 for(const row of rows){
  if(!open(row,stage.key))continue
  const key=path.find(k=>open(row,k)&&!(row.submitted&&['actual','calculation','cap','submission'].includes(k)))
  if(key)candidates.push({key,row})
 }
 // Prefer a child closest to this step. The individual exceptions stay in the list.
 const first=candidates.sort((a,b)=>path.indexOf(b.key)-path.indexOf(a.key))[0]
 return first?{...map.get(first.key),child:first.row.display_name,finalized:first.row.finalized,
  same:candidates.filter(c=>c.key===first.key&&(c.key!=='submission'||!!c.row.finalized===!!first.row.finalized)).length}:null
}
const actionFor=t=>t.code==='nhif_decision_code_missing'?'支給決定の区分を修正する':
 ({receipt:'受付結果を記録する',payment:'保護者の入金を確認する',grant:'国保連の入金を確認する',preflight:'請求内容を確認する'})[t.key]||
 (t.key.startsWith('return:')?'返戻理由を確認する':t.key.startsWith('claim:')?'過誤申立を確認する':t.button||t.short||t.title)
const forward=next=>next&&{kind:'stage',key:next.key}

export function coach({stage,rows,batch,selected,options,group,work,board,previous,next,editing,labels}){
 const key=stage.key
 const [purpose,goal]=lessons[key]
 const hint=(message,button,action)=>({purpose,goal,message,button,action})
 if(editing)return hint('編集中の内容を原簿と見比べ、保存または取り消してください。')
 if(batch){
  if(!selected.length)return hint('同じ処理をする児童を選びます。1名だけでも選べます。')
  const allowed=options.filter(k=>k!=='hold')
  if(!allowed.length)return hint(options.includes('hold')?'この組み合わせでは保留だけが可能です。通常の処理は対象を選び直してください。':'共通の操作がありません。児童を選び直してください。')
  if(allowed[0]==='close'&&!board.close_available)return hint(board.close_notice)
  return hint('',null,{kind:'dock'})
 }
 if(stage.total&&!rows.length)return hint('条件に合う児童がいません。')
 if(!stage.total&&!rows.length&&!work?.blocking?.length&&!work?.waiting?.length)return hint('この工程の対象者はいません。',next?.title,forward(next))
 const named=(row,text)=>row.display_name+'　'+text
 if(key==='actual'){
  const checks=rows.filter(row=>!row.finalized).flatMap(row=>stageTasks(row,key).map(task=>({row,task})))
  const repair=checks.find(({task})=>/^(record|missing):/.test(task.key))
  if(repair)return hint(named(repair.row,repair.task.title),repair.task.key.startsWith('missing:')?'出欠を登録する':'時刻を修正する',{kind:'task',task:repair.task})
  for(const row of rows.filter(r=>!r.finalized)){
   const day=row.actual.snapshot[0].find(d=>conflicts(d).length)
   if(day)return hint(named(row,day.date+'　出席以外の日に'+conflicts(day).join('・')+'の記録があります。出欠と送迎簿を照合してください。'),'当日の登録を見る',{kind:'day',row,day})
  }
  const pending=checks.filter(({task})=>task.key.startsWith('guardian:'))
  const first=pending.find(({task})=>task.item?.blocking||task.critical)??pending[0]
  if(first){
   const {row,task}=first
   const reason=task.item?.blocking||task.critical?'請求確定前に保護者と内容を確認します。':'締めても保護者の確認は残ります。'
   const group=matchingGroup(work,{task})
   const count=group?.count>1?'（'+findingCount(group)+'）':''
   return hint(named(row,task.title)+count+'。'+reason,'保護者の確認を記録する',{kind:'task',task})
  }
  if(!board.close_available&&rows.some(r=>r.action==='close'))return hint(board.close_notice)
 }
 const blockers=work?.blocking??[]
 const remaining=rows.flatMap(row=>stageTasks(row,key).map(task=>({row,task})))
 const urgent=remaining.find(({task})=>!task.wait&&task.code!=='nhif_household_pending'&&(task.critical||task.item?.kind==='fix'||task.mode==='issue'))
 if(urgent&&blockers[0]?.scope!=='office')return hint(named(urgent.row,urgent.task.code==='nhif_decision_code_missing'?'正しいサービス区分で請求するため、受給者証の支給決定区分を登録します。':urgent.task.short||urgent.task.title),actionFor(urgent.task),{kind:'task',task:urgent.task})
 if(blockers.length){
  const first=blockers[0]
  if(first.action?.household&&!board.reviewHousehold)return hint('管理者にきょうだいの受給者証と届出の確認を依頼します。')
  return hint([first.children?.length>3?first.children.length+'名':first.subject,first.title].filter(Boolean).join('　'),first.action?.household?'世帯を確認する':first.action?.label,first.action?{kind:'fix',item:first}:null)
 }
 if(group)return hint(group.unverified?'未確認 '+group.unverified+'件。実行前に内容を確認します。':'',null,{kind:'dock'})
 const active=remaining.find(({task})=>!task.wait&&task.mode!=='action'&&!task.key.startsWith('guardian:'))
 if(active)return hint(named(active.row,active.task.key==='receipt'?'受付通知が届いたら結果を記録します。':active.task.title),actionFor(active.task),{kind:'task',task:active.task})
 if(work?.waiting?.length){
  const parallel=[board.agenda.current,...board.agenda.pending].find(t=>t&&!t.wait&&t.stage!==key&&board.flow.some(s=>s.key===t.stage&&s.done<s.total))
  const alternate=board.flow.find(s=>s.key===parallel?.stage)
  const payment=remaining.find(({task})=>['payment','grant'].includes(task.key))
  const wait=alternate?'回答を待つ間に進められる作業があります。':''
  if(payment)return hint('')
  return hint(wait,alternate?.title,forward(alternate))
 }
 if(stage.total&&stage.done===stage.total)return hint(key==='calculation'?'計算済み。金額と根拠を原簿と比べます。':'',next?next.title+'へ':null,forward(next))
 if(previous){
  const reason={
   actual:'実績が未締めです。',calculation:'計算結果を確認できません。',
   cap:'上限管理の確認が残っています。',
   submission:previous.finalized?'確定済みですが送信記録がありません。':'未確定です。請求内容を確認します。',
   acceptance:'受付結果の確認が残っています。',guardian_invoice:'請求書の配布記録がありません。',
   grant:'国保連からの入金を確認します。'
  }[previous.key]
  return hint([previous.same>1?previous.child+' ほか'+(previous.same-1)+'名':previous.child,reason].filter(Boolean).join('　'),previous.title+'へ戻る',forward(previous))
 }
 return hint(rows.length?'':'条件に合う児童がいません。')
}

// Counts describe the full stage, even when the table is searched.
// A sibling group is one decision. System outages are never counted per day.
const occurrences=item=>['office','month','household','external'].includes(item.scope)?1:item.count
export function findingCount(item){
 const people=item.children?.length||0
 const count=occurrences(item)
 return (people?people+'名・':'')+count+'件'
}
export function matchingGroup(work,action){
 if(!work||!action)return
 if(action.kind==='fix')return action.item
 const task=action.task
 if(!task)return
 return [...(work.blocking||[]),...(work.advisory||[]),...(work.waiting||[])].find(i=>
  i.children?.some(c=>c.id===task.child&&c.task?.key===task.key))
}
export function stageTotal(work){
 if(!work)return ''
 const items=[...(work.blocking||[]),...(work.advisory||[]),...(work.waiting||[])]
 if(!items.length)return ''
 const people=new Set(items.flatMap(i=>i.children.map(c=>c.id)))
 const count=items.reduce((n,i)=>n+occurrences(i),0)
 return '工程全体　'+items.length+'種類・'+count+'件'+(people.size?'（対象 '+people.size+'名）':'')
}
