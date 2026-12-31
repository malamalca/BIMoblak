# BIMoblak MCP

Send JSON-RPC requests to `POST /mcp` with `Content-Type: application/json` and `Authorization: Bearer <token>`. Use HTTPS for deployed servers. Both OAuth access tokens and personal tokens inherit the current account and project permissions.

### OAuth

1. Configure the client with the canonical MCP URL. An unauthenticated request returns 401 with the metadata URL in `WWW-Authenticate`. The two discovery documents are `/.well-known/oauth-protected-resource/mcp` and `/.well-known/oauth-authorization-server`.
2. Register a public client at `POST /oauth/register` with `redirect_uris` and `token_endpoint_auth_method` set to `none`. Use HTTPS callbacks or a loopback HTTP address.
3. Open `/oauth/authorize` using an authorization code, PKCE S256, state, the registered callback and the full MCP URL as the resource. The default scope is `read`. Users may limit a `write` request to reading.
4. Exchange the code and verifier at `POST /oauth/token`. Save the new refresh token after each refresh. Reusing an old token revokes the grant. Send the token and client ID to `POST /oauth/revoke` to disconnect.
5. Users can revoke connections or issue personal tokens under **Moj račun**. The default grant lifetime is 90 days. For browser-based clients, list the specific trusted origins in `Mcp.allowedOrigins`.

### Tools

| Access | Tools |
| --- | --- |
| CDE — projects and files | `list_cde_projects`, `get_cde_project`, `get_cde_overview`, `list_cde_files`, `read_cde_file`, `view_cde_file`, `upload_cde_file`, `move_cde_file`, `set_cde_export_folder`, `list_cde_exports`, `list_cde_documents`, `get_cde_document`, `register_cde_document`, `update_cde_document`, `update_cde_source`, `list_cde_activity`, `mark_cde_activity_seen` |
| CDE — reviews and releases | `submit_cde_file`, `submit_cde_export`, `list_cde_revisions`, `get_cde_revision`, `read_cde_revision`, `view_cde_revision`, `read_cde_linked_revision`, `review_cde_revision`, `share_cde_revision`, `publish_cde_revision`, `withdraw_cde_revision`, `acknowledge_cde_revision`, `transfer_cde_revision`, `set_cde_public_link`, `check_cde_issue` |
| CDE — annotations | `list_cde_annotations`, `annotate_cde_revision`, `discuss_cde_annotation`, `carry_cde_annotations`, `export_cde_bcf` |
| CDE — administrators | `create_cde_project`, `update_cde_project`, `list_cde_members`, `set_cde_member`, `remove_cde_member`, `get_cde_settings`, `create_cde_space`, `configure_cde_space`, `scan_cde_exports`, `verify_cde_storage`, `get_cde_permissions`, `set_cde_account`, `set_cde_sync` |

### CDE

The [CDE portal](CDE.md) and MCP use the same Projects access, company boundary,
project membership, CDE role, stage and discipline. A read grant can read files and authorized revisions. Downloads are audited. Admin tools
require a company administrator. No File Station credentials, raw NAS roots or agent tokens are accepted.

1. Find a linked project with `list_cde_projects`. Pass its `project_id` to `get_cde_project` for the
   permitted stages, purpose codes, reviewer IDs and links. List tools support `q`, `page` and `limit`
   (default 50, maximum 100). Activity uses `before` and `next_before` instead.
2. Use `list_cde_files` with `stage` and optionally `recursive=true` or `trash=true`. Pass the exact
   relative path, size and mtime to `read_cde_file`. Both file readers return base64 by default.
   Use `format=text` for UTF-8 files up to 16 MiB or PDF text extraction. Continue with `offset=next_offset`
   and the returned checksum until the next offset is null. Decode each binary chunk separately.
   Each request checks access again. The server keeps a verified copy, so later parts do not load the file from the
   NAS again. Uploads take a single base64 payload of up to 20 MB (`Mcp.maxUploadBytes`), larger files go through the
   portal. `get_cde_document` lists up to 50 reference revisions, narrow them with `reference_q`.
   `verify_cde_storage` queues the check, read the report later with `get_cde_settings`.
3. Submit WIP using the listed size and mtime or a stable export with its `entry_id` and checksum.
   Use `list_cde_revisions` with `state=mine` for the review queue. Read the protected snapshot with
   `read_cde_revision`. Get the current `review_version` from `get_cde_revision` before each decision.
   Assign, comment, return or reject using `review_cde_revision`. Approve coordination with
   `share_cde_revision`. Managers can publish a shared issue, or approve and publish a pending review
   with `direct=true`. Self-approval is allowed by default when the user has the required rights.
   An explicit project requirement for independent approval still applies. Construction issues require
   `construction=true`. Revocation requires a reason in `comment`.
4. Open discussions are in `list_cde_annotations`. Look at the drawing with `view_cde_revision`, then add an
   annotation at `page`, `x` and `y` with `annotate_cde_revision`. The author can edit, move or remove it while
   the review is pending. `discuss_cde_annotation` replies, resolves or reopens. When a new revision
   arrives, `get_cde_revision` returns `pending_annotations` from earlier revisions to the reviewer. Settle them with
   `carry_cde_annotations` and pass `pending_check` as `check`. `export_cde_bcf` returns the BCF archive in parts.
5. A revision linked from BIMcomposites or BIMquants has no file. Read it with `read_cde_linked_revision` and copy
   the `anchor` of an entry to annotate it. An unpriced schedule never returns prices. `update_cde_source` loads new
   issues or pauses the import.
6. `set_cde_public_link` lets anyone with the link download the latest shared revision without signing in.
   A preview does not return the address.
7. Preview writes first. For external actions the preview checks inputs and permissions without writing
   to the NAS. File availability and contents are checked on execution. Repeat with `dry_run=false`
   only after approval. Re-read the project or revision if a version check fails.

Create a project with `create_cde_project` or find one without a folder with `list_cde_projects` and
`unlinked=true`. Then use its ID with `get_cde_settings`. Create a new folder
or link an available one. Supply the returned settings version for stage changes. SMB sync requires
the verified plan version from `get_cde_permissions`. The NAS agent applies changes on its next run.
`set_cde_member` replaces the whole assignment, so send every stage the member should keep.

These steps stay in the portal because they need a password, key or browser: user accounts, companies, storage
server settings, personal tokens, the first connection of a linked document, files over the upload limit and IFC views.

