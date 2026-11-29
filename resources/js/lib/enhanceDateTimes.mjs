import {h, render} from 'vue'
import DateTimeInput from '../Components/DateTimeInput.vue'

// Keep the shared absence form's canonical name/value and payload unchanged.
export function enhanceDateTimes(root) {
  const cleanups = []
  root.querySelectorAll('input[type="datetime-local"]').forEach(input => {
    const host = document.createElement('span')
    const label = input.getAttribute('aria-label') || input.closest('label')?.textContent.trim() || '日時'
    input.before(host);input.type = 'hidden'
    render(h(DateTimeInput, {modelValue: input.value, 'aria-label': label,
      'onUpdate:modelValue': value => {input.value = value; input.dispatchEvent(new Event('input', {bubbles:true}))},
    }), host)
    cleanups.push(() => {render(null, host);host.remove()})
  })
  return () => cleanups.forEach(clean => clean())
}
