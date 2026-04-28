// Date utility functions for AEC

export const formatDate = (date) => {
  if (!date) return '—'
  return new Intl.DateTimeFormat('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(date))
}

export const formatRelative = (date) => {
  if (!date) return '—'
  const now   = new Date()
  const then  = new Date(date)
  const diffMs= now - then
  const diffSec = Math.floor(diffMs / 1000)
  if (diffSec < 60)  return 'just now'
  const diffMin = Math.floor(diffSec / 60)
  if (diffMin < 60)  return `${diffMin}m ago`
  const diffH   = Math.floor(diffMin / 60)
  if (diffH < 24)   return `${diffH}h ago`
  const diffD   = Math.floor(diffH / 24)
  if (diffD < 30)   return `${diffD}d ago`
  return formatDate(date)
}

export const daysUntil = (date) => {
  if (!date) return null
  const now  = new Date()
  const end  = new Date(date)
  return Math.ceil((end - now) / 86400000)
}

export const expiryClass = (date) => {
  const days = daysUntil(date)
  if (days === null) return ''
  if (days <= 1)  return 'expiry-critical'
  if (days <= 7)  return 'expiry-warning'
  if (days <= 15) return 'expiry-soon'
  return 'expiry-normal'
}
