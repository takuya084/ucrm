import {onMounted,onUnmounted} from 'vue'
import {router} from '@inertiajs/vue3'

// Keep drafts and their baselines in memory only. A submit has its own
// validation and must not be intercepted as navigation away from a draft.
export function useBillingDraft(changed, busy=()=>false) {
  const mayLeave=()=>!busy() && (!changed()||window.confirm('未保存の変更を破棄して戻りますか？'))
  function unload(e){
    if(changed()){e.preventDefault();e.returnValue=''}
  }
  function traverse(e){
    if(e.navigationType==='traverse' && e.cancelable && !mayLeave())e.preventDefault()
  }
  const remove=router.on('before',e=>{
    if(!e.defaultPrevented && e.detail.visit.method==='get'&&!mayLeave())e.preventDefault()
  })
  onMounted(()=>{
    window.addEventListener('beforeunload',unload)
    window.navigation?.addEventListener('navigate',traverse)
  })
  onUnmounted(()=>{
    remove()
    window.removeEventListener('beforeunload',unload)
    window.navigation?.removeEventListener('navigate',traverse)
  })
  return mayLeave
}
