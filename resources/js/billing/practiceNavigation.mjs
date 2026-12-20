import {milestones} from './practiceCases.mjs'

// The server owns the remaining work. These strings describe committed states only.
const links = {
 close:'この月の実績が計算の基準になりました。次は日数と算定条件から請求額を計算します。',
 calculate:'職員の照合・確定・提出はまだです。明細と根拠が合えば、上限額管理の要否を確認します。',
 renew:'旧証を残して新しい期間を登録しました。対象月に新証が適用されるか、計算結果で確かめます。',
 limit:'支給量の登録を原本に合わせました。実績を減らさずに計算できるか確認します。',
 send_list:'負担額は管理先の結果票で決まります。次の資料で自事業所分を確かめます。',
 allocation:'管理後の負担額を反映しました。提出前に明細の負担額と照合します。',
 receive:'関係事業所の負担額が揃いました。配分結果が相手にも届いたか、送付記録を確認します。',
 cap_result:'管理結果を共有しました。調整後の負担額を使って提出前の確認に戻れます。',
 review:'明細の確認が終わりました。提出する内容を固定するため、次は請求を確定します。',
 prepare:'提出用のファイルができました。送信を確認するには、電子請求の控えが必要です。',
 sent:'送信控えを記録しました。受付の成否は、届いた結果票で判断します。',
 receipt:'受付と審査は別です。支払決定は審査結果で確認します。',
 reject:'受付で止まった請求です。再送の前に、通知の理由と原本を照合します。',
 repair:'証番号を訂正しました。訂正した請求が届いたか、再提出分の控えを確認します。',
 resend:'再送しただけでは受付結果は分かりません。再提出分の結果票と照合します。',
 invoice:'請求書の作成と配布は別です。実際に渡したことを配布台帳で確かめます。',
 deliver:'配布まで記録しました。未収額を確かめるため、保護者の入金を累計で照合します。',
 paid:'保護者分の残額を確認しました。国保連の給付分は別に照合します。',
 grant:'事業所が受け取った給付額が分かりました。この額を保護者に知らせるのが代理受領通知です。',
 proxy:'給付額を保護者に知らせた記録が残りました。保護者の入金は別に管理します。',
 release:'保留の原因が解消しました。利用月に戻って、その月の実績を締めます。',
 claim:'提出だけでは取下げは決まりません。控え番号が一致する結果を確認します。',
 claim_result:'申立ての結果を確認しました。精算や再請求が必要か、元の請求に戻って判断します。',
 correct:'訂正で返金が必要になりました。差額の理由を保護者に伝えてから返金します。',
 notify:'案内が済んでも返金は未完了です。実際に返した額を台帳で確認します。',
 refund:'返金を記録しました。訂正後の請求額と入金から返金を引いた額を照合します。',
 balance:'訂正後の請求額と精算額が一致しました。元の入金と返金の両方が経緯を示します。'
}
export function handoff(s){
 if(!s?.review || s.finished)return ''
 if(s.id==='receipt'&&s.key==='rejected')return '再請求が受け付けられました。支払決定はまだです。次の審査結果を待ちます。'
 if(s.id==='receipt'&&s.next==='invoice')return '受付の結果を記録しました。審査とは別に、保護者への請求に使う負担額を確かめます。'
 if(s.id==='calculate'&&s.next==='review')return '職員の照合・確定・提出はまだです。上限額管理のない事例なので、提出前に明細を根拠と照合します。'
 if(s.id==='proxy'&&s.key==='ordinary')return '保護者と国保連の入金を別々に照合し、給付額の通知まで記録しました。'
 return links[s.id] || ''
}
export function continueLabel(s){
 if(!s.next)return s.id==='calculate'?'明細を確認して練習を終了する':'練習を終了する'
 return (s.id==='calculate'?'明細を確認して':'')+milestones[s.next]+'へ'
}

export function officeMessage(office,previous,id){
 if(!previous)return ''
 if(office.finished)return office.key==='mixed_team'
  ?'再受付分は審査待ちです。保留分は自治体の回答後に元の利用月で再確認します。支払決定分は入金照合へ。'
  :'2人とも保護者と国保連の入金を照合し、通知書の配布まで記録しました。'
 if(office.date!==previous.date){
  if(office.rows.some(r=>r.status==='審査結果あり'))return '審査結果が届きました。受付後に差し戻された請求がないか、通知と照合します。'
  return office.date+'の資料が届きました。各行で未処理の記録を確認できます。'
 }
 const row=office.rows.find(r=>r.id===id)
 if(!row)return ''
 const last=row.done.at(-1)
 const other=office.rows.some(r=>r.id!==id&&!r.wait&&!r.settled)
 const wait=other?'ほかの児童を先に進められます。':'次の資料を待ちます。'
 const messages={
   hold:'原簿の利用日は残します。自治体の回答後に支給量を再確認します。',
   track:'負担額の確定には管理先の結果票が必要です。'+wait,
   back:'審査で差し戻されました。原因を直してから再計算し、再提出します。',
   again:'再受付後の審査はこれからです。支払決定を待ちます。',
   finalize:'提出する内容を固定しました。送信用のファイルが必要です。',
   file:'作成と送信は別です。送信控えが届いてから記録します。',
   accept:'受付後に審査があります。支払決定は審査結果で判断します。',
   notify:row.done.includes('paid')?'この児童の両方の入金と通知を確認しました。':'通知は済みましたが、保護者の入金記録が残っています。'
 }
 const text=messages[last] || ({close:links.close,grant:links.grant,cap:links.allocation,send:links.sent,invoice:links.invoice})[last]
 return row.name+'　'+row.status+(text?'。'+text:'')
}
