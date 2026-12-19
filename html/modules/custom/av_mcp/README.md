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
  Taxonomy fields take the name of an existing term.
- `update_draft`: changes the given fields of a draft that is unpublished and
  owned by the token's user, as a new revision. Anything else is refused.

Neither tool publishes, deletes or changes who owns content.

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
  values, so read the text of a page by viewing it.
- `canvas_add_components` adds all of the given components or none.
- A token without the Canvas scopes still sees the Canvas tools in
  `tools/list`, because the bridge lists a tool by the permission the tool
  declares and Canvas Tools declares none; every call is refused.

Canvas Tools builds on Canvas internals, so update `drupal/canvas` and
`drupal/canvas_tools` together.

## Authentication

The `/mcp` endpoint accepts only OAuth 2.1 bearer tokens issued by Simple
OAuth. A browser session is refused, because it would carry all of the user's
permissions instead of only those of the token's scopes.
MCP clients discover the authorization server through
`/.well-known/oauth-protected-resource/mcp` and register themselves through
dynamic client registration at `/oauth/register`.

MCP clients request the `mcp` and `mcp:drafts` scopes, which this module
advertises in the protected resource metadata. Both are umbrella scopes whose
child scopes each grant one permission:

- `mcp:access`: `access mcp server`
- `mcp:content`: `access content`
- `mcp:unpublished`: `view own unpublished content`
- `mcp:drafts:create-<type>`: `create <type> content`, for each type
- `mcp:drafts:edit-<type>`: `edit own <type> content`, for each type
- `mcp:drafts:format`: `use text format content_authoring`

An umbrella grants all of its children, so `mcp:drafts` is its own umbrella
rather than a child of `mcp`: a token granted only `mcp` can't write. The
consent screen lists each requested umbrella on its own line.

The Canvas tools need three more scopes, which mcp_server_oauth advertises
from the tools' configuration:

- `mcp:canvas_create`: `create canvas_page`
- `mcp:canvas_edit`: `edit canvas_page`
- `mcp:canvas_alias`: `create url aliases`, to set a page's URL

They are scopes of their own, not children of an umbrella: an umbrella would
put them under `mcp`, where every read-only token would gain them, and the
bridge checks a tool's scopes by name, so a token holding only an umbrella
would be refused. No scope grants `publish auto-saves`.

A token is limited to the permissions its scopes grant that the user who
authorized it also has. Authors have `access mcp server` and
`grant simple_oauth codes`, so they can authorize clients, but an AI assistant
can't do more than read content, write unpublished drafts and change Canvas
drafts even though authors can edit, publish and delete content. This also
holds for an administrator role (`is_admin`), because no scope grants a role.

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
