# AV MCP

Exposes the site's posts, pages, talks and resources to AI assistants through
the [MCP Server](https://www.drupal.org/project/mcp_server) module, so they
can be used as context while writing.

## Tools

- `list_content`: lists content newest first, optionally filtered by type,
  publication status or a search on title and body.
- `get_content`: returns a single item by id or URL, including its summary,
  the body HTML, SEO fields and, for Layout Builder pages, the text of the
  inline blocks.

Both tools are read-only and use Drupal's node access for the account the
OAuth token belongs to. Unpublished content is only visible to its author.

With the `mcp:drafts` scope, two more tools write drafts for the author to
publish:

- `create_draft`: creates an unpublished post, page, talk or resource owned
  by the token's user, with a revision log message saying it came through
  MCP. A post may be saved without its required hero image, which the author
  adds before publishing; every other required field is still required.
  Taxonomy fields take the name of an existing term. A talk takes an optional
  `date` (`YYYY-MM-DD`, in the site's timezone), which sets its "Authored on"
  and so the date in its URL.
- `update_draft`: changes the given fields of a draft that is unpublished and
  owned by the token's user, as a new revision. Anything else is refused.

A talk's `recording` and `slides` take the id of a media item: a YouTube
video from `media_add_youtube` and a PDF from `media_upload_slides`, or one
that `media_list` finds. Another type of media, or either input on other
content, is refused.

Neither tool publishes, deletes or changes who owns content.

## Media tools

- `media_list`: lists the media library newest first, optionally filtered
  by name or media type, with each item's id, name, type, alt text, a
  thumbnail URL and when it was added. It needs `view media`, which the
  read-only `mcp` scope grants through its child scope `mcp:media_read`.
- `media_upload`: with the `mcp:media` scope, adds one image media item,
  owned by the token's user, from an https link, and returns it as
  `media_list` does. It takes a name, alt text, and optionally a credit
  ("Photo by Jane Doe on Unsplash") and a `source_url`, the https link to
  the page the image comes from. They fill the image's Credit and Source
  fields, and the theme lists the credit, linked to the source, in the
  "Image credits" line at the end of each post that shows the image.

- `media_add_youtube`: with the `mcp:media` scope, adds one YouTube video from
  its link, named after the video unless it's given a name, and returns it as
  `media_list` does. It takes https links to a single video on `youtube.com`
  or `youtu.be`, and stores the plain watch link. YouTube is asked for the
  video, which must be public or unlisted and allow embedding.
- `media_upload_slides`: with the `mcp:media` scope, returns the address to
  send the PDF of a talk's slides to (see "Uploading slides").

To put an image on a Canvas component, pass the item's id as the value of
the component's image prop in `canvas_update_component_props`, for example
`{"headshot": 12}`.

The site downloads the image itself, so `media_upload` only fetches from the
hosts in `av_mcp.settings` (`media_upload.allowed_hosts`, by default
`images.unsplash.com`), over https without a port or login. A host given as
an IP address is refused, and so is a host name that resolves to any private,
loopback, link-local or otherwise non-public address; the download then
connects to the address that was checked. Redirects are followed, at most
three, only to URLs that pass the same checks. The image must be a GIF, JPEG,
PNG or WebP, by its Content-Type and by its content, and no larger than
`media_upload.max_bytes` (10 MB). An image larger than the image field's
maximum resolution (2560×2560) is scaled down to fit, as the media form does
with an upload: validating a media item doesn't. The media item is then
validated, which checks the file against the image field's settings.

No tool deletes, edits or replaces media.

`mcp:media` is an umbrella of its own, not a child of `mcp`, so that a token
gains the right to add media only when it was granted `mcp:media` by name.
Its child scopes grant `create image media`, `create youtube_video media` and
`create slides_pdf media`. Referencing the new file also needs
`access content`, which every token has from `mcp`.

### Uploading slides

A PDF is too large for a tool argument, so `media_upload_slides` takes only a
name, and returns an `upload_url` and the command that sends a file there:

```
curl -sS -T slides.pdf 'https://alexandervarwijk.com/mcp/slides/<secret>'
```

The answer is JSON: the new media item's `id`, `name` and `bundle`, or an
`error`. **The PDF is a public file as soon as it is uploaded**, even while
the talk that uses it is a draft.

- The address needs no OAuth token, because its random secret stands in for
  the one that asked for it. It works for ten minutes and for one request,
  whether or not the file is accepted. The site stores only a hash of the
  secret, and cron removes it when the address was never used.
- The media item belongs to the token's user, who must still be active and
  allowed to add slides when the file arrives.
- The file must be a PDF by its content, and no larger than the slides field
  allows (50 MB). Reading stops at that limit. It is kept in a temporary file
  until it has passed, and a refused file leaves nothing behind.
- The file is the body of a `PUT` request, so PHP's `upload_max_filesize` and
  `post_max_size` don't apply.

## Uploaded images

Every image that is uploaded, through the media form, the media library or
`media_upload`, is turned upright and loses its location and other metadata
(EXIF, XMP, IPTC, comments, embedded previews) before it's stored. The colour
profile stays. `CleaningFileValidator` does this around core's file validation,
which every upload goes through and which may resize the image. The pixels are
only written anew when a JPEG, PNG or WebP must be turned, or is scaled down; an
image that can't be read is stored as it is, and logged. The media library's
upload form also gets the image field's maximum resolution, which core only
applies in the field's own widget.

## Canvas tools

Canvas pages (the landing pages built with Drupal Canvas) are written through
[Canvas Tools](https://www.drupal.org/project/canvas_tools), exposed by the
[MCP Server Tool Bridge](https://www.drupal.org/project/mcp_server_tool_bridge)
as `tool_api__canvas_*` tools. Every change goes to the page's Canvas
auto-save draft. A new page is created unpublished, and nothing goes live
until someone with `publish auto-saves` reviews and publishes the draft in the
Canvas editor. The draft is shared with the editor: edits made there and over
MCP land in the same draft.

Each tool is an `mcp_tool_config` entity in `config/sync`. These are on:

| Tool | Needs |
|---|---|
| `canvas_create_page` | `mcp:canvas_create`, `mcp:canvas_alias` |
| `canvas_update_page_metadata` | `mcp:canvas_edit`, `mcp:canvas_alias` |
| `canvas_add_component`, `canvas_add_components`, `canvas_update_component_props`, `canvas_move_component`, `canvas_delete_component` | `mcp:canvas_edit` |
| `canvas_list_components`, `canvas_get_component_schema`, `canvas_list_targets`, `canvas_get_page_tree`, `canvas_list_auto_saves` | `mcp:canvas_edit` |

These are off, because they act on the live site or outside a page's draft:
`canvas_publish_auto_saves` (publishes), `canvas_delete_page` (deletes a
page), `canvas_discard_auto_save` (throws away a draft, which may hold edits
made in the editor), `canvas_set_homepage` and `canvas_update_site_settings`
(site settings), `canvas_set_default_page_variant` and
`canvas_create_page_variant` (page templates), and
`canvas_create_content_template`, `canvas_update_content_template` and
`canvas_bind_component_props` (content templates). `CanvasToolsTest` fails
when one of them is switched on, or when an update adds a tool.

Known limits of Canvas Tools 1.0.0-beta3:

- Only theme components (SDCs) and code components can be placed. Block
  components, such as a views block, can't: place those in the editor.
- `canvas_get_page_tree` lists the components of a page but not their prop
  values: `canvas_export_page` (below) returns them.
- `canvas_add_components` adds all of the given components or none.
- A token without the Canvas scopes still sees the Canvas tools in
  `tools/list`, because the bridge lists a tool by the permission the tool
  declares and Canvas Tools declares none; every call is refused.

Canvas Tools builds on Canvas internals, so update `drupal/canvas` and
`drupal/canvas_tools` together.

### Exporting a draft to a local copy

`canvas_export_page`, one of this module's own tools, returns the current
draft of a Canvas page, as the editor shows it: the auto-save when there is
one, otherwise the saved page. It gives the page's title, description, alias,
status, page template and image, and for each component its uuid, component
id and version, parent and slot, label and inputs, the prop values as Canvas
stores them. Images and other entities are given by id. It needs the
`mcp:canvas_read` scope and changes nothing.

To preview a live draft in a branch, save the tool's result as JSON and
import it on a local copy:

```
drush av_mcp:canvas-import page.json
```

This creates a new, unpublished Canvas page with the same components. An
alias that is already in use is left out, and so are images and other
entities that don't exist on the copy; the command lists them. It refuses to
run on Upsun.

### Preview links

A preview link shows the current draft of a Canvas page to someone without an
account (see the AV Preview module). With the `mcp:canvas_share` scope, three
of this module's own tools manage them:

- `canvas_create_preview_link`: makes a link to a page that works for 1, 7
  (the default) or 30 days, with an optional label, and returns its URL and id.
- `canvas_list_preview_links`: lists the links that work, also those made on
  the site. Only a hash of a link's secret is stored, so the URL isn't in it.
- `canvas_revoke_preview_link`: ends a link by its id.

## Authentication

The `/mcp` endpoint accepts only OAuth 2.1 bearer tokens issued by Simple
OAuth. A browser session is refused, because it would carry all of the user's
permissions instead of only those of the token's scopes.
MCP clients discover the authorization server through
`/.well-known/oauth-protected-resource/mcp` and register themselves through
dynamic client registration at `/oauth/register`.

MCP clients request the `mcp`, `mcp:drafts` and `mcp:media` scopes, which
this module advertises in the protected resource metadata. `mcp` and
`mcp:drafts` are umbrella scopes whose child scopes each grant one
permission, and so is `mcp:media` (see "Media tools"):

- `mcp:access`: `access mcp server`
- `mcp:content`: `access content`
- `mcp:unpublished`: `view own unpublished content`
- `mcp:media_read`: `view media`
- `mcp:drafts:create-<type>`: `create <type> content`, for each type
- `mcp:drafts:edit-<type>`: `edit own <type> content`, for each type
- `mcp:drafts:format`: `use text format content_authoring`
- `mcp:media:create-<type>`: `create <type> media`, for images, YouTube videos
  and PDF slides

An umbrella grants all of its children, so `mcp:drafts` is its own umbrella
rather than a child of `mcp`: a token granted only `mcp` can't write. The
consent screen lists each requested umbrella on its own line.

The Canvas tools need five more scopes. mcp_server_oauth advertises the
first three from the tools' configuration, and this module advertises
`mcp:canvas_read` and `mcp:canvas_share` with `mcp` and `mcp:drafts`:

- `mcp:canvas_create`: `create canvas_page`
- `mcp:canvas_edit`: `edit canvas_page`
- `mcp:canvas_alias`: `create url aliases`, to set a page's URL
- `mcp:canvas_read`: `export canvas_page drafts`, this module's permission
  for `canvas_export_page`
- `mcp:canvas_share`: `share canvas_page previews`, AV Preview's permission
  for the preview link tools

They are scopes of their own, not children of an umbrella: an umbrella would
put them under `mcp`, where every read-only token would gain them, and the
bridge checks a tool's scopes by name, so a token holding only an umbrella
would be refused. `mcp:canvas_read` grants a permission of its own rather
than `edit canvas_page`, so a token that may only read drafts can't change
them through Canvas's own API. No scope grants `publish auto-saves`.

A token is limited to the permissions its scopes grant that the user who
authorized it also has. Authors have `access mcp server` and
`grant simple_oauth codes`, so they can authorize clients, but an AI assistant
can't do more than read content, write unpublished drafts, add media, change
Canvas drafts and share them through preview links, even though authors can
edit, publish and delete content. This also holds for an administrator role
(`is_admin`), because no scope grants a role.

User 1 is limited the same way only while core's super user policy is off.
`sites/default/platformsh.services.yml` turns it off on Platform.sh, so there
user 1 needs a role with `access mcp server` and `grant simple_oauth codes`
(such as Author) to authorize a client. Where the policy is on, such as a
local install without that file, a token user 1 authorizes can read every
draft whatever its scopes.

## Required secrets

An RSA key pair at `/app/files_private/oauth/{private,public}.key`, used to
sign access tokens. Generate it with
`drush simple-oauth:generate-keys /app/files_private/oauth` after creating the
directory.
