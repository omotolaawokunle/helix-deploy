import type { Site } from '@/types'

/** The site's public address: https once its certificate is active, http otherwise. */
export function siteUrl(site: Pick<Site, 'domain' | 'sslStatus'>): string {
  return `${site.sslStatus === 'active' ? 'https' : 'http'}://${site.domain}`
}
