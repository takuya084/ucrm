// A repair link carries a target, never an implicit selection for a write.
export function monthLink(href, origin=window.location.origin) {
  if (!href) return href
  const url=new URL(href, origin)
  if (url.origin!==origin || !url.searchParams.has('month') ||
      !/\/billing\/(daily-records|returns|error-claims|reservation-review|extension-support|reductions)$/.test(url.pathname)) return href
  url.searchParams.set('overview','1')
  return url.href
}
