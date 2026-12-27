// The server supplies acknowledgment keys. Shared keys occur once per batch,
// even if the same item affects every child. Never derive them from translated text.
export function acknowledgement(rows) {
  const items=Object.assign({},...rows.map(row=>row.preflight?.items??{}))
  const parts={local:0,office:0,system:0}
  const areas={}
  for(const key of Object.keys(items)){
    const area=items[key]
    areas[area]??={total:0,shared:0}
    areas[area].total++
    if(!key.startsWith('child:'))areas[area].shared++
    if(key==='reservation')parts.system++
    else if(key.startsWith('reduction:'))parts.office++
    else parts.local++
  }
  return {items,parts,areas,total:Object.keys(items).length}
}

export function monthTasks(cell) {
  // Keep every underlying link in the day register. Collapse only links to the
  // same monthly register, never across different actions or blocking states.
  const groups=new Map(),result=[]
  for(const task of cell.tasks??[]){
    const type=task.key.split(':')[0]
    if(!['guardian','transport'].includes(type)||!task.item?.href||task.direct||task.wait){
      result.push(task)
      continue
    }
    const group=[type,task.item.href.split('?')[0],!!task.item.blocking,!!task.critical].join('|')
    if(!groups.has(group)){
      const entry={...task,days:[]}
      result.push(entry)
      groups.set(group,entry)
    }
    groups.get(group).days.push(task)
  }
  for(const task of groups.values()){
    const days=task.days
    if(task.key.startsWith('guardian:')){
      task.summary=result.length===1 ? cell.text : (task.item.blocking?'相違':'確認待ち')+days.length+'日'
    }else if(days.length>1){
      const legs=new Set(days.map(day=>day.key.split(':').at(-1)))
      task.summary=(legs.size===2?'迎え・送り':legs.has('pickup')?'迎え':'送り')+' '+days.length+'件'
    }
  }
  return result
}

export function currentWork(work,review) {
  if(!work || review?.configured!==false || review.offline || review.failed || review.unchecked)return work
  return {...work,advisory:work.advisory.filter(i=>i.group!=='common:reservation')}
}
