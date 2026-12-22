import {stageTasks,conflicts} from './stageSheet.mjs'

// Read-only projection. The agenda, the stage scope and the submitted
// tokens stay authoritative. No advice can enable an operation.
const lessons={
 actual:['請求額の土台になる出欠・時刻・送迎を原簿と照合します。','原簿と一致した対象者の実績を締める'],
 calculation:['基本報酬に支援記録に基づく加算・減算を反映します。','計算結果を支給決定と算定根拠に照らして確認する'],
 cap:['複数の利用先を合わせた負担が上限を超えないよう調整します。','管理先と対象を確認し、必要な書類の授受と配分を記録する'],
 submission:['請求内容を確定し、国保連へ提出するデータを作ります。','外部での送信後に送信を記録する。ファイル作成だけでは未送信です'],
 acceptance:['提出した請求が受け付けられたか通知と照合します。','受付結果を記録し、返戻があれば理由と再提出結果を確認する'],
 guardian_invoice:['ご家庭に請求する利用者負担額と内訳を確認します。','請求書を作成し、渡した分の配布を記録する'],
 guardian_payment:['請求額と実際の受取額を照合します。','入金日と累計額を記録し、不足や過入金の処理を確認する'],
 grant:['国保連からの給付費を支払通知と照合します。','振込日と実額を記録し、請求額との差を確認する'],
 proxy:['事業所が代理で受け取った額をご家庭に知らせます。','受領額を確認し、通知書の交付を記録する']
}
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
  return hint(selected.length+'名を選択中。下端の「'+labels[allowed[0]]+'」で対象を確認します。','対象を見る',{kind:'dock'})
 }
 if(!stage.total&&!rows.length&&!work?.blocking?.length&&!work?.waiting?.length)return hint('この月に対象者はいません。',next?'次の対象工程へ':null,next&&{kind:'stage',key:next.key})
 const named=(row,text)=>row.display_name+'　'+text
 if(key==='actual'){
  const checks=rows.filter(row=>!row.finalized).flatMap(row=>stageTasks(row,key).map(task=>({row,task})))
  const repair=checks.find(({task})=>/^(record|missing):/.test(task.key))
  if(repair)return hint(named(repair.row,repair.task.title),'原簿と照合する',{kind:'task',task:repair.task})
  for(const row of rows.filter(r=>!r.finalized)){
   const day=row.actual.snapshot[0].find(d=>conflicts(d).length)
   if(day)return hint(named(row,day.date+'　出席以外の日に'+conflicts(day).join('・')+'の記録があります。出欠と送迎簿を照合してください。'),'当日の登録を見る',{kind:'day',row,day})
  }
  const pending=checks.filter(({task})=>task.key.startsWith('guardian:'))
  const first=pending.find(({task})=>task.item?.blocking||task.critical)??pending[0]
  if(first){
   const {row,task}=first
   const reason=task.item?.blocking||task.critical?'相違・再確認は請求確定前に解消します。':'締めは実績の固定です。保護者確認の代わりにはなりません。'
   return hint(named(row,task.title)+'。残り'+pending.length+'件。'+reason,'この日の確認へ',{kind:'task',task})
  }
  if(!board.close_available&&rows.some(r=>r.action==='close'))return hint(board.close_notice)
 }
 const blockers=work?.blocking??[]
 const remaining=rows.flatMap(row=>stageTasks(row,key).map(task=>({row,task})))
 const urgent=remaining.find(({task})=>!task.wait&&task.code!=='nhif_household_pending'&&(task.critical||task.item?.kind==='fix'||task.mode==='issue'))
 if(urgent)return hint(named(urgent.row,urgent.task.short||urgent.task.title),'該当箇所へ',{kind:'task',task:urgent.task})
 if(blockers.length){
  const first=blockers[0]
  return hint([first.children?.length>3?first.children.length+'名':first.subject,first.title].filter(Boolean).join('　'),first.action?'対応を始める':'確認箇所へ',first.action?{kind:'fix',item:first}:{kind:'findings'})
 }
 if(group)return hint('下端の「'+group.button+'」で対象を確認してください。','操作へ移動',{kind:'dock'})
 const active=remaining.find(({task})=>!task.wait&&task.mode!=='action'&&!task.key.startsWith('guardian:'))
 if(active)return hint(named(active.row,active.task.key==='receipt'?'受付通知が届いたら結果を記録します。':active.task.title),'対象を開く',{kind:'task',task:active.task})
 if(work?.waiting?.length){
  const parallel=[board.agenda.current,...board.agenda.pending].find(t=>t&&!t.wait&&t.stage!==key&&board.flow.some(s=>s.key===t.stage&&s.done<s.total))
  const alternate=board.flow.find(s=>s.key===parallel?.stage)
  const payment=remaining.find(({task})=>['payment','grant'].includes(task.key))
  const wait=work.waiting[0].title+'。'+(alternate?'待つ間は「'+alternate.title+'」を進められます。':'回答や入金を受けてから記録します。')
  if(payment)return hint(wait,'入金を照合する',{kind:'task',task:payment.task})
  return hint(wait,alternate?'別の作業へ':'待ち先を見る',alternate?{kind:'stage',key:alternate.key}:{kind:'findings'})
 }
 if(stage.total&&stage.done===stage.total)return hint('この工程の対象者は全員完了しました。',next?'次の工程へ':null,next&&{kind:'stage',key:next.key})
 if(previous)return hint('先に「'+previous.title+'」を確認します。','未完了の工程へ',{kind:'stage',key:previous.key})
 return hint(rows.length?'一覧の未完了の項目を確認してください。':'絞り込み条件に合う児童がいません。')
}
