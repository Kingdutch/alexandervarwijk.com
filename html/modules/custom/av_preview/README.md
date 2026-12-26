# AV Preview

Secret links that show a Canvas page to someone without an account.

Make, list and revoke them with "Preview links" in the operations of a page at
`/admin/content/pages`; `/admin/content/preview-links` lists the links to all
pages. This needs the permission `share canvas_page previews`. AV MCP has tools
that do the same.

- A link shows the page's current draft, as the Canvas editor shows it, or the
  saved page when there is no draft. It follows later edits, and it keeps
  working after the page is published. Published pages can be shared too.
- It works for 1, 7 or 30 days. An expired or revoked link gives "page not
  found" at once, and so does a link to a deleted page.
- The secret is 256 random bits, and only its SHA-256 hash is stored (in the
  expirable key-value store, which cron cleans up). So a link is shown only
  when it's made. The hash is the id by which it's listed and revoked.
- Previews are never cached, by Drupal or by a proxy, and ask search engines
  to stay away. The address isn't sent to other sites: there is no `Referer`,
  and no Simple Analytics.

Images on a draft are public files, with or without a link.
