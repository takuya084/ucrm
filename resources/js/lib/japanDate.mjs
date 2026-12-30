const formatter = new Intl.DateTimeFormat('sv-SE', {
  timeZone: 'Asia/Tokyo', year: 'numeric', month: '2-digit', day: '2-digit',
})

export const japanDate = (now = new Date()) => formatter.format(now)
