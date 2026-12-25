import {onMounted,onUnmounted,ref} from 'vue'

// The global header wraps on smaller screens and may include a return link.
export function useSheetTop(){
 const top=ref(0)
 let observer
 onMounted(()=>{
  const header=document.querySelector('.workspace-page-header')
  if(!header)return
  const update=()=>{
   const style=getComputedStyle(header)
   top.value=['fixed','sticky'].includes(style.position)
    ? Math.ceil(header.getBoundingClientRect().height)+(parseFloat(style.top)||0) : 0
  }
  observer=new ResizeObserver(update)
  observer.observe(header)
  update()
 })
 onUnmounted(()=>observer?.disconnect())
 return top
}
