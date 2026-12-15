// The plain /logout link has no CSRF token: use the platform's tokenized one instead.
export function resolveLogoutUrl(url, platformLogoutUrl) {
  if (!url || "/logout" === url) {
    return platformLogoutUrl || "/logout"
  }

  return url
}
