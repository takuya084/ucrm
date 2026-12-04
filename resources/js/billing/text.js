/** Copy is owned by PHP BillingGuide; missing copy never exposes an internal key. */
export function billingText(guide,key,values={}) {
 const template=guide?.ui?.[key]??guide?.ui?.check_record??''
 return template.replace(/\{([a-zA-Z0-9_]+)\}/g,(_,name)=>String(values[name]??guide?.ui?.check_record??''))
}
