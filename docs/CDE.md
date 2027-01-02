# BIMoblak CDE

BIMoblak provides live WIP browsing, export indexing and formal revisions to Projects. Files remain on the company's chosen [storage server](#storage-settings). With Synology, the portal uses the [Synology File Station API](https://global.download.synology.com/download/Document/Software/DeveloperGuide/Package/FileStation/All/enu/Synology_File_Station_API_Guide.pdf) through the PHP server. Browsers receive application URLs and never receive the NAS login or session ID.

## Moving a linked project

Pause portal writes and scheduled tasks during the move. Withdraw managed grants on the old NAS before disconnecting it. Back up the database, project tree and agent state. Copy the full project including protected storage and update the company root or File Station URL. From the repository root, preview the move using the project's UUID and its exact old URL with the original folder name.

```sh
bin/cake cde relocate PROJECT_UUID 'https://old-host:5001/Projects/Building' --folder Building
```

This checks the previous location key, destination folders and every recorded snapshot. Confirm the destination and WIP files independently, especially for a project without revisions. Repeat with `--apply` to update only the specified project, invalidate the scan index, queue a full scan and disable managed SMB. The command never moves NAS files or transfers DSM identities. After a server address change, verify and link the accounts for the new server in **Team and permissions**. Run `bin/cake cde verify PROJECT_UUID`, review the SMB preview, then re-enable access and resume the schedules.

## Installation

From the repository root, update Composer's autoloader and apply both sets of migrations to the intended database.

```sh
composer dump-autoload
bin/cake migrations migrate
bin/cake migrations migrate -p Cde
bin/cake cache clear_all
```

The application owns the project and membership tables. It also owns `cde_spaces` for project links, `cde_entries` for the export index, `cde_documents` for permanent registrations, `cde_revisions` for submission and approval records, `cde_review_events` for assignments, comments and decisions, `cde_synology_accounts` for identity links and `cde_smb_assignments` for project opt-ins.

## Storage settings

Each company selects its own storage server in the portal. A company administrator opens **Shramba**. A system administrator opens **Podjetja → Shramba** for any company. Projects of a company always use its own server, also for external members.

1. Select [Local storage / SMB](../connector/README.md), [Synology](#synology), [Nextcloud](#nextcloud), [SharePoint](#sharepoint), [Dropbox](#dropbox), [Google Drive](#google-drive) or [S3](#s3) and enter the connection.
2. Enter the company folder. It must already exist. Companies on the same server must use separate folders that do not contain each other.
3. Select **Preveri povezavo in shrani**. The portal signs in and reads the folder. It saves the settings only if this succeeds.

The portal encrypts passwords, secrets and tokens in the database and never shows them again. An empty password field keeps the saved one, but only for the same address and account. The key depends on `Security.salt`, so back up `config/app_local.php` together with the database. After a change of the salt, enter the passwords again.

If the company already has linked projects, a change of the server or folder needs a confirmation. These projects stay closed until you [relocate them](#move-projects-to-another-server).

The portal connects to the address that a company administrator enters, including addresses in your network. It uses only HTTPS with a valid certificate, does not follow redirects and does not show the answer of the server. Block addresses that the portal must not reach in the firewall.

**Upgrade.** Earlier versions kept one server for all companies in the `Cde` section of `config/app_local.php`. The migration copies `url`, `account`, `password`, `tenant`, `provider` and `roots` to each listed company, so linked projects keep working. If these values come from environment variables, set the variables for the migration command too. Then run `bin/cake smoke_check`, check each company in the portal and remove the old values. `Cde.syncKeys` stays in the file.

The application reaches files through `App\Lib\Storage\StorageInterface`. To add a server, implement this interface, register the class in `StorageProvider` and add its fields to `templates/Companies/storage.php`. The value of `server()` is part of every stored project location, so keep it unchanged for linked projects. SMB permission sync and account links work only with Synology.

### Local storage / SMB

The [Rust connector](../connector/README.md) opens an outbound WSS connection to Apache. A separate CakePHP CLI process routes commands from the portal and scheduled scans. The virtual folder `/Projekti` maps to the folder selected on the device. Changing the device changes the project location. Keep direct SMB permissions separate from portal roles.

### Synology

- Use the HTTPS base URL reachable by PHP. Omit `/webapi`, share paths and credentials from the URL. The server certificate must be trusted by PHP. The client uses `SYNO.API.Auth` v3 and File Station v2 endpoints with password login. It does not answer interactive MFA prompts.
- The company folder is a File Station path starting at a shared folder. For `/Projects`, the folder picker offers direct projects and groups projects one level down under four-digit years, such as `2025/Building` and `2026/Building`. Year folders are group headings.
- To include folders like `_p2026`, enter `/Projects/_p{{year}}`. The last part is a template for the entire folder name and `{{year}}` matches four digits. Plain years remain available. The base path, existing links and automatic creation of new projects stay unchanged. Update the [DSM agent](../nas/README.md) before using nested paths with SMB sync. This works with every provider.
- The dedicated account needs list, read, folder creation and upload permissions. Only the application should write to `_CDE_STORAGE`, `02_SHARED` and `03_PUBLISHED`. Restrict `_CDE_STORAGE` to the service account and trusted administrators. Grant eligible SMB users read-only access to the release folders. Verify inherited access separately. The WIP sync task does not configure these protected ACLs. Keep it separate from NAS administration. The optional [DSM task](../nas/README.md) manages dedicated CDE groups and folder ACLs. Use a test project to verify the permissions before inviting collaborators.

### Recover a storage password

In a private interactive terminal on the application server, run the following command with the company UUID from **Podjetja**.

```sh
php bin/cake.php cde password COMPANY_UUID
```

Sign in with an active BIMoblak system administrator account or an administrator account of that company. The password prompt hides input. The command displays the saved Synology service password or Nextcloud app password once and logs the administrator and company IDs. It refuses redirected input or output. Avoid recorded sessions and clear the terminal scrollback afterwards. Hidden input uses PowerShell on Windows and `stty` on Linux.

The command reads the stored value without contacting the storage server. If the original `Security.salt` is unavailable or the password has changed on the server, set a new password and update **Shramba**. For SharePoint, renew the application secret. For Dropbox and Google Drive, reconnect the account in **Shramba**.

### Check the storage server

Create an empty test folder that the service account can write to, outside linked projects. Then run this as the web server user:

```sh
bin/cake cde check_storage COMPANY_UUID /Test
```

The company UUID is in **Podjetja**. The command creates one `_CDE_CHECK_…` folder there and tries every storage operation with random content: names with special characters, upload, download, replacement, moves including a staged revision, refusal to overwrite and a Word document that must stay unchanged. Then it removes the folder. It does not read or change the database or other files. It stops at the first failure and exits with an error. If it cannot remove its folder, it prints the path.

Add `--size 256` to check the largest upload that the portal accepts by default. This also checks the limits and timeouts of a reverse proxy. The check works with every provider. For SharePoint, start the path with the library, for example `/Documents/Test`. It does not check folder permissions of other people.

### Interruptions of a cloud service

Nextcloud, SharePoint, Dropbox, Google Drive and S3 can limit requests (429) or stop for a while (502, 503, 504). The portal repeats a request at most twice. It follows a `Retry-After` of up to ten seconds and otherwise waits about one and two seconds. It never repeats an interrupted write without that header. After three interrupted downloads in a row, a scan stops and keeps the previous index. Outages are in the error log.

### Nextcloud

BIMoblak uses the [Nextcloud WebDAV API](https://docs.nextcloud.com/server/stable/developer_manual/client_apis/WebDAV/basic.html). The automated tests use a simulated server. [Check the storage server](#check-the-storage-server) and try a test project before you use it for real projects.

1. In Nextcloud, create a service account and share the project folders with it. Allow it to read, create, change and delete. Create an app password for it.
2. In [Storage settings](#storage-settings), select **Nextcloud**. Enter the HTTPS address, including a subfolder such as `https://cloud.example.com/nextcloud`, the user ID (not the display name or email) and the app password.
3. Enter the company folder as a path in the files of this account, for example `/Projects`. The portal does not create it, so a revoked share cannot start a second, empty tree.
4. Allow request bodies of at least 256 MiB on the reverse proxy in front of Nextcloud.
5. Set folder permissions in Nextcloud yourself. Portal roles do not change them. Give people direct access only to the WIP folders they need and nobody except the service account write access to `02_SHARED`, `03_PUBLISHED` and `_CDE_STORAGE`.

Keep the Nextcloud trash enabled. WebDAV deletes a folder together with its content. The portal checks that a folder is empty right before removing it, but a file added at that moment goes to the trash of the service account.

The address and the account are part of the project location. After changing either, [relocate the projects](#move-projects-to-another-server).

### SharePoint

BIMoblak uses [Microsoft Graph](https://learn.microsoft.com/en-us/graph/api/resources/driveitem?view=graph-rest-1.0) and signs in as an application, without a user. The automated tests use a simulated server. [Check the storage server](#check-the-storage-server) and try a test project before you use it for real projects.

**Word and Excel files cannot become revisions.** SharePoint Online writes its own properties into Office files when it stores them, and [this cannot be turned off](https://learn.microsoft.com/en-us/answers/questions/513739/sharepoint-modifying-internal-file-structure-of-wo). The portal requires protected copies with an unchanged checksum, so it refuses to submit a file that SharePoint changed and asks for a PDF. The storage check reports this in its Word step. These files still work in WIP. Submit a PDF instead.

1. In Microsoft Entra, register an application and create a client secret. Note when the secret expires, because the portal loses access to the files on that day.
2. Give the application the Microsoft Graph application permission `Sites.Selected` and grant admin consent. This permission alone gives no access.
3. A SharePoint administrator then [grants the application](https://learn.microsoft.com/en-us/graph/permissions-selected-overview) the `write` role on the one site that holds the projects. If the storage check reports refused access although the grant exists, the tenant may need a wider role for the site.
4. In [Storage settings](#storage-settings), select **SharePoint**. Enter the address of the site such as `https://example.sharepoint.com/sites/Projects`, the tenant ID, the application (client) ID and the value of the secret.
5. Enter a company folder that starts with the displayed name of a library, for example `/Documents/Projects`. The name depends on the language of the site. The library must already exist. Keep a project in one library and do not rename the library.
6. Allow the server to connect to `login.microsoftonline.com`, `graph.microsoft.com` and `*.sharepoint.com`.
7. Set permissions in SharePoint yourself. Portal roles do not change them. Give people direct access only to the WIP folders they need and nobody except the application write access to `02_SHARED`, `03_PUBLISHED` and `_CDE_STORAGE`.

Do not turn on required check-out, content approval or required columns for the library. Notebooks and shortcuts to other sites are not shown. Microsoft limits the number of requests. The portal waits for short pauses and otherwise reports that SharePoint is unavailable. Deleted empty folders go to the recycle bin of the site.

### Dropbox

BIMoblak uses the [Dropbox API](https://docs.dropboxapi.com/dropbox-api/) with one connected account. The automated tests use a simulated server. [Check the storage server](#check-the-storage-server) and try a test project before you use it for real projects.

1. Use a dedicated account that does not belong to one person. If you use a team space, give this account access to the project folders.
2. In the [Dropbox App Console](https://www.dropbox.com/developers/apps), create an app with scoped access and **Full Dropbox**. In **Permissions**, allow `account_info.read`, `files.metadata.read`, `files.content.read` and `files.content.write`. Do this before you connect the account, because later changes need a new connection. The portal does not need the app secret.
3. In [Storage settings](#storage-settings), select **Dropbox**. Enter the app key and the company folder, for example `/Projects`, and select **Nadaljuj**.
4. Sign in to Dropbox with the dedicated account, open the approval page from the portal, allow access and copy the code to the portal. The connection stays valid until you revoke it.
5. Allow the server to connect to `api.dropboxapi.com` and `content.dropboxapi.com`.
6. Set folder permissions in Dropbox yourself. Portal roles do not change them. Give people direct access only to the WIP folders they need and nobody except the connected account write access to `02_SHARED`, `03_PUBLISHED` and `_CDE_STORAGE`.

Paths start at the root of the account or of its team space. In a team space, the folder of the member is a part of the path, for example `/Name Surname/Projects`. Dropbox ignores the case of letters in names. Online documents such as Paper are not shown. Dropbox deletes a folder together with its content. The portal checks that a folder is empty right before removing it, and a file added at that moment can be restored from the deleted files.

### Google Drive

The portal supports **My Drive** and **shared drives**. Use a dedicated Google account with access only to the project data it needs. BIMoblak requests the [Drive scope](https://developers.google.com/workspace/drive/api/guides/api-specific-auth) (`https://www.googleapis.com/auth/drive`) to work with existing folders and files created outside the portal. This restricted permission covers the entire account. Check Google's verification requirements before offering the connection to external users.

1. In [Google Cloud](https://console.cloud.google.com/), enable Google Drive API, configure the OAuth consent screen and create an [OAuth client for a web application](https://developers.google.com/identity/protocols/oauth2/web-server). Add the exact redirect URI formed by appending `/companies/google-callback` to `App.fullBaseUrl`, for example `https://bimoblak.example.com/companies/google-callback`.
2. Set `GOOGLE_DRIVE_CLIENT_ID` and `GOOGLE_DRIVE_CLIENT_SECRET` for both the web server and scheduled commands. Alternatively set `GoogleDrive.clientId` and `GoogleDrive.clientSecret` in `config/app_local.php`. All companies use this client. Each company authorizes its own account and has its own encrypted refresh token. Allow outbound HTTPS to `oauth2.googleapis.com` and `www.googleapis.com`.
3. Create the company folder on the drive. Give the dedicated account permission to read, create, update, move and trash items. Manage access in Drive yourself. Restrict write access to `02_SHARED`, `03_PUBLISHED` and `_CDE_STORAGE` to the connected account.
4. In **Shramba → Google Drive**, leave the shared drive ID empty for My Drive. For a shared drive, open its top-level folder and copy the ID after `/folders/`. Enter the exact path from that drive's root, for example `/Projects` or `/Projects/_p{{year}}`.
5. Select **Poveži Google Drive**, follow the approval link and sign in with the dedicated account. After returning, select **Preveri povezavo in shrani**. The previous storage remains active until this check succeeds. Use **Ponovno poveži račun Google Drive** to renew a revoked grant.
6. [Check the storage server](#check-the-storage-server) and try a test project. Automated tests use a simulated Drive API.

Drive permits duplicate names. Keep names unique in each folder. The portal refuses ambiguous paths and incomplete listings. A simultaneous creation can leave two entries that need renaming in Drive. Shortcuts and native Google documents are hidden. Export them as ordinary files to use them in the portal. Empty folders and discarded staging files go to the Drive trash. A file added just as its folder is trashed can be recovered there.

For relocation use the exact previous location, including case, for example `https://drive.google.com/drive/folders/DRIVE_ROOT_ID/Projects/Building`. The ID identifies the root of My Drive or the shared drive.

### S3

Run `composer install` to install the AWS SDK for request signing. No database migration is needed for S3 on installations with company storage settings.

1. Create a private bucket and a folder such as `Projekti/` in it. The folder must contain an object or an empty marker named `Projekti/`. Keep public access blocked. Use separate buckets or non-overlapping prefixes for different companies.
2. Give the service account permission to list the bucket and read, write and delete objects within its assigned area. It needs to distinguish a missing key (404) from denied access (403). Restrict write access to protected revisions and release folders to BIMoblak. The portal does not configure bucket policies or SMB permissions.
3. In **Shramba → S3** enter the HTTPS service endpoint, for example `https://s3.eu-central-1.amazonaws.com`, the provider's signing region, for example `eu-central-1`, and the bucket name, for example `bimoblak`. Omit the bucket from the endpoint. Use the default path style or select **Ime vedra v poddomeni** when the provider uses a bucket subdomain with a valid TLS certificate.
4. Enter the access key ID, secret access key and company folder, for example `/Projekti`. Select **Preveri povezavo in shrani**. This checks read access. Enter the secret again when changing the endpoint, region, bucket, addressing style or access key ID. The portal supports static keys with AWS Signature V4.
5. Before linking projects, [test the storage server](#check-the-storage-server) in a dedicated empty folder. For example, create `Projekti/Test/` and run `php bin/cake.php cde check_storage COMPANY_UUID /Projekti/Test --size 256`. The check also detects ignored write and delete conditions. Use a provider that passes the check. Automated tests use a simulated S3 service.

The provider must support ListObjectsV2 with delimiters and pagination, HEAD, GET, PUT, CopyObject and DELETE, quoted ETags, [conditional writes](https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-writes.html) and [conditional deletes](https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-deletes.html). Files use single PUT requests. Keep [object keys](https://docs.aws.amazon.com/AmazonS3/latest/userguide/object-keys.html) within 1,024 UTF-8 bytes, including the project path and revision folders. Avoid file and folder names that differ only by case.

S3 has no move operation. Moves into `_CDE_STORAGE`, such as submissions and the trash, use a [server-side copy](https://docs.aws.amazon.com/AmazonS3/latest/API/API_CopyObject.html) of the checked version, so a submission does not transfer the file while its document is locked. Other moves, and services without this operation (501), use a temporary local file, upload the destination without replacement and compare its SHA-256. The source is deleted only after the copy is confirmed. A failed move can leave both copies. Check both paths before retrying. Budget for temporary disk space, transfer costs and scheduled scans and verification. When relocating from S3, supply the exact previous location, for example `s3+https://s3.eu-central-1.amazonaws.com/bimoblak/Projekti/Building`. Paths are case sensitive.

### Move projects to another server

After a change of the storage server or company folder, projects stay closed until you relocate them. This is a task for the administrator of the portal server:

1. Stop the scheduled scan and the DSM permission task. Withdraw SMB access on the old NAS if people must no longer use it.
2. Copy the complete project folders, including `_CDE_STORAGE`, and keep the modification times.
3. Change the [storage settings](#storage-settings) of the company and [check the server](#check-the-storage-server). Then run `bin/cake cde relocate PROJECT_UUID https://nas.example.com:5001/Projects/Building` with the old address and folder. Run it again with `--apply` after it succeeds.

The command verifies every revision. A project with Word or Excel revisions can fail this check on SharePoint, because SharePoint changes these files during the copy. Try the preview before you move people to the new server.

## Link and scan

1. As a company administrator, open an active project's dashboard and select **Create CDE**. The portal creates a new project folder under the configured company root and opens stage selection. It converts the project number and title to an ASCII folder name, for example `2026-01_Hisa_Cebelica`. Renaming the project later does not rename its NAS folder. To use a folder that already exists, choose **Link project folder** and select its relative path.
2. Setup creates `00_PROJECT`, `04_CONSTRUCTION` and `06_HANDOVER` plus the selected documentation stages. Defaults are `01_DPP`, `02_DGD`, `03_PZI` and `05_PID`. Each stage contains `01_WIP`, `02_SHARED` and `03_PUBLISHED`. Setup adds `_CDE_STORAGE` at the project root. Export folders are selected in WIP. Archive is virtual. Existing physical `04_ARCHIVE` folders are left untouched. Existing files are kept. If provisioning fails, correct the permissions and retry. A partially completed run can leave empty folders on the NAS.
3. In the project's Users panel, add or edit a member. Assign a CDE role, at least one stage and a discipline for contributors. The assignment applies to the selected stages that exist in the linked project. Partner company administrators use their assigned role on external projects. DSM account mapping is restricted to the project's own company.
4. Schedule `bin/cake cde scan` every minute with the [supplied timer](../README.md#cde-scheduled-tasks). Use `bin/cake cde scan PROJECT_UUID` for one project. The administrator can also choose **Project settings → Storage and synchronization → Scan exports**. Scanning is independent of page visits. Run two successful scans at least 60 seconds apart to verify a new export. Live browsing needs no scheduled task.
5. Open `/cde` or use the CDE link on the project dashboard. The CDE project selector lists only accessible active projects with a CDE. Choose a stage, browse folders or search, and select a filename to open its viewer. In WIP, select **Name**, **Date** (last modified) or **Size** to sort the list. Select the same heading again to reverse the order. Folders stay above files. **WIP → Models** filters the live WIP tree to IFC and IFCZIP files. To upload, open the destination in **WIP → Folders**, select **+ Upload**, then drop one file on the card or click it to choose a file. The file uploads immediately to the displayed folder without overwriting existing files. At the WIP root and in All files, Models or search results, **+ Upload** explains how to open a writable folder.

| Role | WIP access |
| --- | --- |
| Company administrator | All company projects, setup, membership management and manual scans |
| CDE administrator or manager | Read and upload across disciplines in assigned stages |
| Contributor | Read and upload only inside the assigned discipline in assigned stages |
| Reviewer | No private WIP. Can review assigned submissions and approve sharing in assigned stages. Publication requires a manager or administrator |
| Site viewer | No private WIP. Only current PZI releases explicitly authorized for construction |
| No CDE role | No portal access unless already a company administrator |

## Portal navigation

Click the project name to return to the landing page for the current stage. The header groups the project and stage selectors, notifications, settings, construction site and account menu on the right. Available actions depend on your role. The account menu shows your role and discipline. Project information is under the gear for managers and administrators and in the account menu for other members.

The [CDE tools on the MCP server](MCP.md#cde) use the same access rules for files, reviews, releases and administration.

- Contributors open in **WIP**. They also have **Register**, **Annotations**, **Shared** and **Published**. Managers and administrators also have **My reviews**.
- Reviewers open in **My reviews** and can use **Register**, **Annotations**, **Shared** and **Published**.
- Site users open directly in **Authorized for construction**. The site view hides the workflow tabs and groups current authorized PZI releases by discipline in the order configured for the stage. Each group lists the latest publications first. Files without a discipline appear last. Expand **Search** to search or filter by discipline and document type. **Refresh** below the list keeps the current filters.
- **Register** groups documents, revision history and the archive. Filtering the two revision lists searches each visible submission separately. The last scan time appears in **Register → Documents** and **Storage and synchronization**.

## File actions and Trash

The **WIP** tab and the **WIP** breadcrumb open the only accessible top-level folder directly when there is just one. Contributors start in their assigned discipline. Managers and administrators can find loose files saved directly in the WIP root through **All files**. Portal uploads require a subfolder.

In **WIP** and **Register**, click a file row to preview its contents. The row highlights when you point to it. Click an outlined revision button such as **R02 · Shared** to open the review for that submission. A revision that is both shared and published has one button with both statuses. Folder rows open the folder.

WIP shows only the latest submission in each row and its action menu, including search results and **Models**. A working copy with pending changes still shows **In preparation**. Use **Register** to compare independent shared and published revisions, or **Revision history** for earlier submissions.

The register previews the working copy when available. Rows showing a specific revision, including **Revision history** and **Archive**, preview that exact snapshot. When the working copy is unavailable, the row shows the latest visible revision number and previews that snapshot. If neither copy is available, the row opens **Document details**. The info icon also opens document details.

Right-click a file for actions such as **Register file** and **Download file**. On a keyboard, focus the filename and press Shift+F10. On touchscreens, press and hold the row.

Choose **Submit revision** from the row menu or the working preview to select a purpose and reviewer. For a registered WIP file outside the export index, the menu fetches its size and modification time when the action opens. A stable indexed export uses the scanned checksum. The server verifies the selected file again on submission.

After a successful submission, the portal opens the review of that exact revision. If you have permission to approve and publish it directly, select **Approve for publication** and save the review. Construction issues also require explicit authorization for construction.

**Shared**, **Published**, **Revision history** and **Archive** each show one row per visible revision. Click a row to open the exact revision shown. Right-click, use the three-dot button or press Shift+F10 for actions including downloading that revision and viewing its submission and release details.

**Move to Trash** moves a single file to `_CDE_STORAGE/_TRASH/<stage folder>/<relative WIP path>`. The File Station account needs permission to create folders and move files between WIP and this private directory. Keep direct access to the storage directory restricted. The portal applies the same project, stage and discipline checks in **WIP → Trash** as in WIP.

Choose **Restore** to return a file to its original location. A repeated move to Trash stores the new copy under a unique `_CDE_TRASH_<id>` directory next to the first copy. Select the desired copy to restore it. Restore resolves the original WIP folder and stops if the filename is occupied. Registrations and submitted revisions are retained. Restored exports need a fresh scan before submission. The portal has no permanent delete action.

## Changing disciplines

Open the **gear beside the stage selector → Stages and disciplines** as a company administrator. Check the stages to enable. Use **Add discipline** on the target stage to add a project-specific code (for example `GEO`). Enter the code inline. Press Enter to select it in that stage and offer it in the others, or save the settings directly. Save the settings to create the folders and make the code available for project membership. This uses the existing JSON column in `cde_spaces` and requires no schema migration.

Adding a discipline provisions its WIP, export and Shared folders. Removing a stage or discipline hides it from the portal, blocks direct downloads and uploads and excludes it from subsequent scans. Membership assignments remain in place. Managers still have access to unclassified WIP files and unrelated folders.

Setup creates only missing folders and records the standard paths it created for each stage. Cleanup checks only those paths, starting with discipline directories, and requests non-recursive removal only for an empty listing. Pre-existing folders and older projects without creation records are protected. Files, custom subfolders, nonempty directories and project-wide folders stay on the NAS. If cleanup fails, the new settings remain in effect and the administrator sees a warning.

Without the scheduled DSM task, reconcile NAS group membership and folder ACLs separately whenever changing a project assignment. Synology Drive configuration is outside BIMoblak.

## Link a Synology account and preview SMB access

1. As a company administrator, open the project gear → **Team and permissions**. The project must have a linked CDE folder. Use **Manage project members** to edit the underlying roles, stages and disciplines.
2. Verify the person's existing local DSM username and enter it beside their BIMoblak account. Alternatively, [export the DSM user list](https://kb.synology.com/index.php/en-nz/DSM/help/DSM/AdminCenter/file_user_export?version=7) and select the CSV to suggest usernames. Use UTF-8, a header row and usernames in the first column. Comma, semicolon and tab separators are supported. The browser reads the file locally for this page only. BIMoblak receives the chosen username and never needs the user's password.
3. Check **Include in this SMB plan** for the current project if desired. Click **Link account**. The link can be reused across projects on this NAS. A case-insensitive DSM name can belong to only one BIMoblak user. Reserved and configured service accounts cannot be linked.
4. Review the proposed group names and relative WIP paths under each user. On another project, check the box and choose **Save changes** to include the same account there. To remove the user from one plan, uncheck the box and save. **Unlink from all projects** clears the mapping and its project choices before you can link a replacement account.

The preview computes desired access from saved BIMoblak data. The [scheduled DSM task](../nas/README.md) verifies local accounts on the NAS and reports to BIMoblak via HTTPS. Once a recent preflight succeeds for the current plan, an administrator can enable automatic updates for that project. The task must also run with `--apply`. The two fields `cde_spaces.smb_sync` and `cde_spaces.smb_report` hold this choice and the most recent report. The preview does not inventory effective access from other ACLs or groups.

Company administrators have all enabled stages. Other managers use assigned stages only. SMB access covers enabled discipline directories. Managers can still use the portal for loose files and unrelated WIP folders. Contributors only receive their assigned discipline in matching stages. Reviewers, viewers, users without Projects access, inactive users and inactive projects receive no grants. Removing and re-adding a member requires opting in again. Changes to roles or enabled stages on an existing membership recalculate the plan without clearing its saved choice.

## Working files and formal submissions

1. **WIP** opens the selected folder live. All files, search and Models request a recursive listing. Filename, relative path, byte size and modification time come from File Station. Ordinary saves have no CDE history. Configure Synology snapshots or Drive versioning separately for recovery. **Register file** assigns a permanent document UUID without copying content. Registration is scoped to the project, stage and relative path. After a move or rename, use the existing document card to relink the working path before registering or submitting the new file.
2. The scanner indexes selected WIP folders recursively. In an active stage, managers and administrators can open a folder menu in WIP and choose **Set as export folder**. Multiple selections can overlap. Removing a selection keeps files, documents and revisions. Descendants remain included if a parent is selected. The first scan or folder change after upgrade detects existing `05_EXPORT` and `EXPORT` directories directly under WIP and each active discipline. New stages start with no selections. Protect the project-level `_CDE_STORAGE` before the first submission. The first successful scan replaces the legacy WIP index. No scan deletes NAS files. Temporary, hidden and zero-byte files are skipped.
3. New and modified exports must have unchanged size and modification time for `stableSeconds` (default 60) across scans. This is a stability heuristic. A paused copy can appear stable. The scheduler hashes new or changed stable candidates. The Scan exports button queues a full checksum refresh for the next `cde scan` run, including files with unchanged size and modification time. The stability interval uses local observation time, so clock skew on the NAS does not block registration. The register compares checksums with the latest formal submission. An incomplete directory listing preserves the previous index. An unreadable export is flagged in the register and retried on the next scan. Other exports continue normally. After three consecutive connection failures the scan stops with an error, keeps the previous index and leaves a queued full scan pending. No SMB editor identity is inferred.
4. **Submit revision** requires a purpose. CDE checks the selected export against its scanned metadata and SHA-256, registers it if necessary and assigns the next revision number. It writes and verifies a new protected copy such as `_CDE_STORAGE/PZI/ARC/A101/R01/A101.pdf`. MariaDB stores the path, checksum, size, source modification time, purpose, submitter ID and submission time. No ordinary upload creates a revision. Allow enough PHP temporary space for two copies of the largest file.
5. **Register → Revision history** shows submitted revisions and authorization history. The assigned reviewer can approve sharing. A manager or administrator can authorize publication for the recorded purpose directly during review or after sharing. Each action records the actor and time. Shared and Published advance independently using verified protected contents and stable SMB paths such as `03_PZI/02_SHARED/ARC/A101.pdf` and `03_PZI/03_PUBLISHED/ARC/A101.pdf`. Contributors can read current releases across disciplines within assigned stages. **Register → Archive** shows superseded revisions that are no longer current in either view. No duplicate archive folder is required.

Back up MariaDB and the project tree consistently, including `_CDE_STORAGE`. Retain protected contents with their audit records under the project's retention policy. The application never overwrites or purges a protected revision. NAS uploads and database commits are separate operations. A retry can reuse a leftover protected file or first release mirror only after verifying its size and SHA-256. If verification fails, reconcile the reported relative path before retrying. Never overwrite an unexpected protected file.

Optional `Cde` settings include `stages` (code to directory map), `stageColors` (code to color scheme), `disciplines` (defaults to ARC, STR, MEC, ELE), `stableSeconds`, `extensions` and `maxUploadBytes` (default 256 MiB). Use distinct directory names and uppercase codes. The color schemes are `olive`, `magenta`, `amber`, `violet`, `petrol`, `green`, `blue` and `slate`. Built-in stages have default schemes and custom stages use `slate`. Align PHP and reverse proxy request size and timeout limits. Upload validation checks the extension, size and filename and does not perform malware scanning.

Files that passed the checksum check stay in `tmp/cde_files`, so partial MCP reads and repeated downloads do not load them from the NAS again. `Cde.cacheBytes` limits their size (default 2 GiB, zero turns the cache off) and `Cde.cachePath` moves them. Permissions are checked on every read. The folder contains project files, so keep it outside `webroot` and off shared storage. Unused copies are removed after seven days. `cde verify` always reads the NAS. Protected revisions and public links support `Range`, so an interrupted download can continue.

A new revision is first copied to `_CDE_STORAGE/_STAGING`, verified and then moved to its permanent folder. An interrupted submission can leave a copy there. The integrity check reports it after a day.

An export that cannot be read is retried after 1, 2, 4 and more minutes, at most an hour apart. A changed file or **Scan exports** retries it at once.

## Document register

**Register → Documents** lists one row per registered UUID in the selected stage. In active stages the next successful scan registers stable PDF, IFC, IFCZIP and DWG exports, including files indexed before the upgrade. The audit trail credits BIMoblak CDE. A repeated scan of the same path preserves the UUID, edited metadata and revision history. For other files, right-click a file in WIP and select **Register file**. An explicit submission also registers the selected file. A normal WIP save never creates a revision. The initial number and title come from the filename. A PDF floor plan may be classified as a drawing, while an IFC is classified as a model. Document numbers may repeat across formats. Without [project rules](#document-register) they are only display labels.

When a missing export matches a new file by latest checksum, stage, discipline and extension, the register offers **Possible move**. Check the proposed path and save the old card to keep the UUID. A match does not establish identity. Register a separate document explicitly in WIP if appropriate. An untouched scanner registration without revisions or source links may be absorbed during relinking. Manual registrations and edited cards are protected. The register flags duplicate release names before submission. Rename one of the files and relink it before issuing both.

Use the **State** filter to find documents in preparation (no submission yet), changed exports (different from the last submission), revisions in review, shared revisions and published revisions. A missing working file stays registered. Changes and missing files reflect the latest successful export scan. Select **Submit revision** on a stable export in the register to start a review. Registering a file alone sends no review notification.

- The card shows the number, title, type and, when configured, content classification. **Additional settings** contains the responsible designer, source document (for exports) and reference revision. Discipline follows the WIP folder. Editing requires working access. A user with only revision access sees the metadata of the newest revision they may read. Search by label, title, classification code, filename, responsible person or UUID. Filtering by state uses the corresponding revision's metadata.
- The register splits `A.01.01 - Tloris pritličja.pdf` into number `A.01.01` and title `Tloris pritličja`. It also recognizes spaced en and em dashes, or a code containing a digit followed by a space or underscore. An underscore splits the name only if no digits follow it, so `2201_ARC_TL_001.pdf` keeps the whole code as its number. A name without a clear separator stays in the number field with a blank title. The same defaults appear on older untouched registrations. Saved edits and revision snapshots are preserved.
- **Stages and disciplines → Submission rules → Document numbers and classification** holds optional rules for the whole project. Enter one part of the number per line, for example `Discipline: ARC, STR`. In a code `#` is one digit and `*` any letters or digits. Choose the separator. With numbering rules enabled, the number must be unique in its stage and file format, so the PDF, DWG and IFC of one drawing may share it.
- Enter the classification system agreed in the EIR. Select **Require a code on submission when a classification system is set** if required by the EIR. Existing systems keep their previous requirement. For `Uniclass`, the card suggests a short list of codes with descriptions. Other codes and systems accept manual entry. Check the code against the agreed table and document contents. BIMoblak checks for a missing required code only. In MCP, use `classification_system` and `classification_required` in `configure_cde_space`.
- The portal, MCP, BIMcomposites and BIMquants apply the rules at submission. The portal opens the document card for corrections. If you change systems, review the codes on working documents before resubmitting. Each revision keeps its original number parts, code and system.
- On an export card, select a registered source in the same project, stage and discipline. One source, such as a PLN, can have several independently versioned outputs. A reference can also link to one exact accessible shared or published revision in another stage of the same project.
- **Relink a moved or renamed file** updates the working path in MariaDB after checking the new path on Synology. It must remain in the same stage, discipline and working area (ordinary WIP or export), keep the extension and have no existing registration. The UUID, history, protected contents and release names remain intact. Relinking does not move bytes on the NAS.
- Each new submission records the document metadata at that time. Pre-migration revisions use their stored filenames as fallback labels. Editing metadata alone never changes a release or creates a new revision.

## Document annotations and BCF export

The main **Annotations** tab counts open discussions across all readable revisions in the project, including earlier revisions and other stages. Site users can reach the same list from **Authorized for construction**, limited to revisions they can read. The list starts with open discussions. Filter by state or stage, or search for a file, comment, reply or author. WIP and Register revision buttons count open discussions on that revision. Replies never increase these counts.

Select a row to open the discussion on its revision. Each card shows the author, date and comment. Expand **Replies** to see the conversation, newest first. Cards follow the latest activity. In active projects and stages, users with working access and the assigned reviewer can reply, resolve or reopen a discussion. **Cancel reply** discards the unsent draft. Changing the discussion state leaves the review decision unchanged.

The filter beside **Export BCF** controls both cards and pins. The default is open discussions. A link to a specific resolved discussion selects the resolved filter. Open pins are blue and turn red when selected. Select the same pin or card again to clear the selection. Resolved pins and cards stay grey and have a green status badge.

Open a pending revision in **My reviews**. In the **Annotations** tab choose **New annotation**. Click the drawing, image or a surface of the submitted IFC or IFCZIP model, enter a comment beside the preview and choose **Save annotation**. Use **Move pin** to adjust the location before saving. Repeat for each issue. Each save records a separate review comment and uses the existing comment notification rules.

For Markdown, select a passage in the rendered revision, choose **Add annotation**, enter a comment and choose **Save annotation**. The selection can span formatting and paragraphs, up to 4,000 UTF-16 code units. Click a highlight to open its discussion or select a discussion to locate the passage. Links inside a highlight still open their target. **Change selection** moves the highlight. Each discussion keeps the quote and its position in that revision. The BCF description includes the quote.

The WIP and revision viewers render UTF-8 `.md` and `.markdown` files up to 2 MiB locally. Larger files remain downloadable. Raw HTML is shown as text and images appear as their alternative text. External HTTP(S) links open in a separate tab. If you override `Cde.extensions`, include both extensions to enable uploads.

While you can still decide the review, open **⋮** on your own annotation to edit its text, move the pin or confirm removal. When placing or moving a pin, click as many times as needed. **Save annotation** records only the last position and snapshot. **Esc** cancels the entire edit, including text changes, and closes the editor. Edits and moves preserve the pin number and BCF topic ID. Removed pins disappear from the document and future exports. Their numbers stay reserved and previous entries remain in **History**.

**Decision** contains the review or publication form for eligible users. **Details** shows document metadata and the available administrative actions. **History** lists review events in order. Switching tabs preserves drafts on the open page. Save annotations before submitting a final decision.

Select a pin to read it. Use **Annotations** or **Show on document** in the review history to jump to a different page or focus a model point. PDF coordinates are relative to the displayed page. Model coordinates are in metres in the original IFC coordinate system. Marking a model isolates the submitted revision so other coordination layers stay out of the snapshot. Anyone who can read the revision can see its comments, pins and replies. The full decision history and BCF export are restricted to review participants. A new revision starts without pins.

**Export BCF** downloads a [BCF XML 2.1](https://github.com/buildingSMART/BCF-XML/tree/release_2_1) archive with one topic per marked comment. Topic IDs remain stable across downloads. Each topic includes the revision, author, date, comment, replies, status and location. The display filter does not restrict the export. IFC topics include a perspective viewpoint focused on the point, the section plane if active and the element GlobalId when available. Open the corresponding model in the receiving application. For PDFs and images the topic describes the page and percentages from the top left. With PHP GD enabled, the archive also contains a marked PNG snapshot for each new annotation. The original documents and unmarked comments are excluded. The downloaded archive contains internal information.

Apply the CDE migration `20261229090000` before using the feature. Back up the nullable `anchor` and `snapshot` fields with `cde_review_events`.

### Carrying open annotations into a new review

Apply migration `20261231120000` and clear the model and translation caches. When opening a pending review, the authorized reviewer sees unchecked discussions on earlier readable revisions of the same document. Unchecked items remain available even if a submission was skipped. Follow the revision link to compare the original in a separate tab.

- **Corrected** records verification on this revision. **Dismiss** records that the question no longer applies, with an optional reason. Both keep the original discussion intact.
- **Place and carry** opens a draft. Check the suggested position or select a new one and save. Sheets use the same page and fractional position. IFC checks the visible surface at the original point against its GlobalId. Markdown and linked schedules require a unique matching passage or label. A missing or ambiguous match requires manual placement.
- **Carry all** and **Carry without location** leave marked discussions unpinned until the reviewer chooses **Set location**. Unmarked comments stay unmarked. Only confirmed pins appear in this revision's BCF export. The topic GUID follows the original pin.

The current discussion links back to readable earlier conversations. Replies and screenshots remain on their respective revisions. Continue the conversation on the newest copy. Project totals count only active ends of chains. A warning on the decision tab allows an explicit override for unchecked items. The warning applies to the portal review form only.

## PDF preview and reviews

Choose **Compare revisions** in the PDF reader to compare a working copy or revision with an earlier readable snapshot of that document. The first choice is the latest eligible revision. For multi-page PDFs, choose the matching pages independently. The browser processes both PDFs locally. Closing the comparison discards alignment and selection.

**Differences** shows removed ink in red, additions in green and shared content in grey. Use **Tools** to jump to a change, select a rectangular area, or pick the same two well-separated points on each drawing in the same order to correct offset, rotation and uniform scale. Use **Overlay**, **Side by side** or the individual revision buttons to check the original drawings. Drag to pan and scroll to zoom. With the drawing focused, Space switches between versions.

The change list groups nearby pixels on a bounded overview. Small changes may be missed, and different plotting styles or poor alignment can create extra marks. Check the enlarged drawing before drawing conclusions.

Document cards request a first-page PNG for PDFs. Install Poppler's `pdftoppm` alongside `pdftotext` or set `Poppler.pdftoppm` to its full path. If rendering fails, the browser falls back to PDF.js. JPG, JPEG, JFIF, PNG, GIF, WebP, BMP and AVIF use PHP GD for thumbnails with a browser fallback. WIP and revision views can also display these images directly, subject to browser codec support.

Opening an IFC or IFCZIP preview captures the first fitted view of the primary model. The viewer sends a PNG of at most 480 pixels on its longest side using a short-lived ticket. The server validates and re-encodes the image with GD. Captures are private to the user who generated them. Until a capture is available, the document card offers a direct link to open the model without downloading it in the background.

The server caches successful thumbnails in `tmp/cache/cde_thumbnails` for one day. Each request checks access and compares the live WIP size and modification time or the stored revision checksum. Use `bin/cake cache clear cde_thumbnails` to clear the images, for example after restoring WIP files with unchanged sizes and timestamps.

Select a filename to open its working copy or the exact listed revision. PDFs open in the local PDF.js reader. Other formats show a **Download file** button without fetching the contents automatically. The reader and the download use the same permission checks. A working preview can change. A review always reads the checksum-verified snapshot from protected storage. Archived copies display a warning. A currently published revision stays current even when a newer revision is in review or shared. The reader loads the entire PDF and renders one page at a time. Use the download link for unsupported or password-protected PDFs.

Use **+** and **−** or **Ctrl + Plus** and **Ctrl + Minus** to zoom around the centre of the PDF view. Hold **Ctrl** and use the mouse wheel over the PDF to zoom around the pointer. **Fit width** fills the available width. **Fit page** keeps the entire page visible as you resize the window or change pages.

In **Stages and disciplines**, turn on independent review to prevent the submitter from approving sharing or publication, including direct publication. The default allows self-approval. Assign a different reviewer or leave the review for another coordinator. Once rejected, returned or fully withdrawn, the latest content can be submitted again for the same purpose as a new revision. A pending review or a current release still blocks a duplicate. The server also refuses the submitter's own return, rejection, comment and annotation, including over MCP. A coordinator who submitted the revision can still assign another reviewer.

1. Choose a reviewer when submitting a working file or stable export, or leave it with the project coordinators. Only active eligible users in the project and stage appear. Existing unassigned submissions are available to managers and administrators. They can reassign an open review from the revision page.
2. **My reviews** shows pending submissions in the selected stage assigned to the signed-in user. Managers and administrators also see unassigned work. A reviewer can access assigned snapshots and current releases without WIP access. Reassignment removes the previous assignment's access.
3. Open a revision to see its purpose, author, timestamps, state and checksum. Add comments without closing the review. Return for correction or reject with a required reason. Both decisions close that review and block release. Submit changed content from WIP or the register to start a new review. Earlier snapshots, comments and decisions remain available in history. A newer submission supersedes an earlier pending review.
4. Select **Approve for sharing** to update Shared. Managers and administrators can then authorize publication of the current shared revision. Alternatively, a manager or administrator handling an unassigned review or a review assigned to them can select **Approve for publication** and **Save review**. This publishes the protected snapshot and closes the review without changing Shared. An older shared revision cannot replace a current newer publication. After revocation, publishing an older shared drawing requires acknowledgment of the newer publication number and, for construction, a separate construction confirmation. Assignments, comments and decisions are recorded against the revision with actor and time. Only users with working access and the assigned reviewer can see the internal decision history. Readers of a release can see its authorization details.

## Public download links

In **Shared**, project managers and administrators can open the row menu and choose **Public link → Create public link → Copy link**. Anyone with the URL can download the verified file without signing in. The same URL follows each new approval for sharing. Pending revisions, WIP edits and separate publication decisions leave the download unchanged.

**Revoke public link** keeps the document in Shared. Withdrawing it from Shared also invalidates the link. Creating a link again produces a different URL. Downloads require an active project and stage with the document's discipline enabled. The audit trail records link creation, revocation and anonymous downloads. Configure the public HTTPS address in `App.fullBaseUrl` and treat URLs in access logs as sensitive. Each address can start 60 downloads of one link in ten minutes (`Cde.publicLinkLimit`, zero turns the limit off).

## Withdrawing releases

Use the row menu in **Shared** or **Published**, or open the revision. In an active stage, project managers and administrators can withdraw either release. A reviewer can withdraw their own sharing decision. Revoking publication requires a reason. The internal review history records the decision, time, actor and reason. Release recipients receive a notice through the existing notification queue without the internal comment or a file link.

Withdrawal clears only the selected release. It keeps the original approval, protected revision, receipts and the other release. It never restores an earlier version. When neither release remains, the revision appears in **Archive** for authorized readers. Revocation ends site access and printed QR codes show a warning. Previously downloaded files and paper copies remain with their recipients.

The service account needs permission to move verified release copies into `_CDE_STORAGE/_WITHDRAWN/<revision UUID>/<channel>`. Restrict this folder like the other protected storage. If File Station is unavailable or the mirror differs from the snapshot, CDE still withdraws access, warns the operator and logs the failed move. Immediately restrict access to the affected SMB copy and reconcile it with the audit log before issuing a replacement. The integrity check reports remaining live copies without an active release.

## Purpose and permitted use

The submission form offers stage-specific purposes. DPP adds project conditions, DGD opinions and permit, PZI tender and construction, and PID as-built verification, occupancy and handover. Coordination, review and reference are available in every stage. A release to Shared allows coordination. Publication grants the submitted purpose. A PZI construction release requires the manager's explicit confirmation. Site viewers only see the current published PZI revision with that grant. Publishing a later tender therefore removes the earlier construction release from site access. A later working or shared revision on its own does not.

Existing free-text purposes are preserved and grant no site access. In the register use **Reissue for another purpose** to submit identical content under a new purpose. This makes a new immutable snapshot and starts review again. It cannot change a previous authorization. Portal restrictions do not change NAS permissions. Do not give site-only users direct SMB access to a mixed-purpose Published folder.

## Retention and permanent deletion

A company administrator can enter **Hrani do** under **Uredi projekt**. The project cannot be permanently deleted up to and including that date, whether it is active or archived. While the period runs, the date can only be extended. A system administrator can also shorten or clear it to correct a mistake. Without a date the project can be deleted as before.

The date protects the project record in BIMoblak: revisions, metadata, decisions and the activity log. It does not protect files on the storage server or the database itself, so keep tested backups of both for the same period. Migration `20270101090000` adds the `retain_until` column to `projects`. Clear the model cache after applying it.

## Handover to the client

Open **Predaja** in the stage menu. A project manager enters a title, chooses the client, optionally adds the requirements and acceptance criteria, and selects published revisions. **Approve and hand over** records the approver, the time and the exact revisions. All published revisions are preselected, up to 900. Select fewer in a larger stage, because PHP reads at most 1000 form fields by default.

The client is a project member who can review this stage, usually with the reviewer role. The approver cannot choose themselves. Only the chosen client can accept or reject the handover, once. Rejection requires a reason. Acceptance requires every revision to be still published. The record never changes, so prepare a new handover after a correction. Later revisions do not replace the ones in the record.

In the register and WIP, revision buttons appear in ascending numerical order. Select the number to open the review. In the middle, connected dots mean shared, a green open book means published, a book with a blue left page and a green right page means shared and published, and a box means archived. Hover over the middle icon, focus it with Tab or tap it to see the current state, purpose and permitted use. The history below lists who submitted, shared or published that revision and when. Select the heading to open the review.

The right section shows the latest handover action. A green tray with a check means accepted and a red tray with a cross means rejected. A grey tray with a minus marks an accepted revision that has been replaced or withdrawn. A clock means pending and a plain dash means no handover is visible. Hover over the handover icon, focus it with Tab or tap it to see the decision, any client comment and **No longer published** when applicable. Select the title to open the handover record and browse earlier decisions.

Previews show the handover details and any rejection reason directly. A rejection does not revoke publication. If the drawing must no longer be used, a manager can choose **Published → Revoke publication** and give a reason. Sharing is controlled separately.

The menu shows the client how many handovers wait for a decision. No email is sent. Site viewers have no access to handovers, and MCP has no tools for them. Permanent deletion of a project also deletes its handovers. Migration `20270101080000` adds the `cde_handovers` table. Apply it together with the code, because every stage page reads this table.

## Notifications and audit trail

The **Notifications** bell in the header shows relevant notices for the signed-in user and stage. A review request goes to the assigned reviewer or, when unassigned, the coordinators. Comments and negative decisions notify the submitter and responsible designer with working access. New shared and published releases notify eligible stage readers, including readers of revised references. References keep their original revision ID. The actor is excluded. Each notification links to an authenticated revision. The application does not send files, private comments or NAS links by email.

The bell counts unread items for this stage. Opening the feed marks the displayed notices as read. This is separate from mail delivery and publication acknowledgement. Discussion notices link to the original comment. Replies and status changes notify eligible authors and responsible designers, plus the assigned reviewer or the coordinators for unassigned reviews. Migration `20261230110000` adds the read timestamp and the discussion link to the activity log and notification tables.

Schedule `bin/cake cde notify` every minute with the [supplied timer](../README.md#cde-scheduled-tasks) after configuring the default CakePHP mail transport, `Email.default.from` and the trusted public `App.fullBaseUrl` in the CLI environment. The command processes up to 100 due messages per run and rechecks access before delivery. Obsolete notices are skipped. Delivery failures retry with increasing delays up to five attempts. A worker claim expires after 15 minutes. A crash after SMTP acceptance but before marking a message sent can result in a duplicate. Stop the worker during restores and review the queue before resuming.

Publication recipients can acknowledge receipt on the exact revision page. Managers can inspect the recipient list, sending status and receipt time. Acknowledgement does not authorize or modify a revision. Managers and administrators can open **Project settings → Audit trail** for the selected stage. It records registration, metadata changes, relinks, uploads, review events, releases, receipt and successful portal file responses. A download entry means the application prepared the response. It cannot certify transfer completion, reading, or SMB activity. The log starts at deployment. Earlier review decisions remain on the revision card. Include `cde_activity_logs` and `cde_notifications` in the same backup as the revision tables.

## Direct submission from WIP

Open the context menu on an individual WIP file and select **Submit revision**. Choose the purpose and reviewer. The portal checks size and modification time against the listing before and after the read, hashes the resulting stream and verifies the protected snapshot. The user should finish saving before submission. The explicit action does not move the file or index other WIP files. An overwrite in WIP after submission leaves the review, published copy and all earlier revisions intact. Submission from the register checks the current file against the scanned SHA-256. A repeated submission of the same bytes for the same purpose is blocked.

Moving a working file to Trash leaves the published snapshot intact. Upload a replacement to the same folder with the same filename to keep the document ID. The working row shows **In preparation** until you select **Submit revision**. For example, replacing a published R01 leaves R01 in Published while the replacement is a draft. After submission, R02 enters review. R01 remains published until it is revoked or a new revision is published.

The WIP list uses portal upload events, file size and modification time to detect replacements. A direct edit outside the portal that preserves both size and modification time may go undetected. The server verifies the content when you submit it.

## Integrity and stage transitions

Run `bin/cake cde verify` for all linked projects or add one project UUID. Schedule during low traffic. The [supplied timer](../README.md#cde-scheduled-tasks) runs nightly at 02:30. Administrators can queue a check from **Project overview** or **Storage and synchronization → Verify files**. Schedule `bin/cake cde verify --requested` every minute to process requests from the portal and the MCP tool `verify_cde_storage`. Refresh the page to see the last result. The project list links administrators to reports with issues.

The check reads protected copies and both current release mirrors, verifies SHA-256 and size, and reports inconsistent records, missing files and unexpected files. It skips WIP trash, withdrawn copies and quarantine. The report shows up to 100 issues. Check incomplete or concurrent runs again before investigating discrepancies. Install the updated [DSM agent](../nas/README.md) to report protected folder ACLs.

An **Unexpected file** has no matching path in the current inventory. A failed database commit after a successful storage move, a project folder reused after deletion, or restoring storage and the database from different dates can leave such files. Compare the activity log and matching backups in isolation. Never overwrite a protected copy to resolve a mismatch.

Company and system administrators can open **Storage and synchronization → File integrity**, expand **Move to quarantine** under one unexpected file and confirm the move. Run a fresh check for older reports without file metadata. The portal checks current registrations and release paths and requires a nonempty file with the same size and modification time. It moves the file without replacement to `_CDE_STORAGE/_QUARANTINE/<UUID>/<original project-relative path>`. Keep this directory restricted like the rest of protected storage. The page shows the last 20 moves with the actor, time and destination. A successful move queues a new check. No scheduled check moves or deletes files.

Inactive linked projects remain readable to authorized members through existing links. Portal writes and automatic export scans are disabled. Disabling a stage preserves its settings for reactivation. Use Completed for stages with current releases. Removing these stages is blocked.

**Stages and disciplines** includes planned, active, on hold and completed. Existing stages default to active. Other states are read-only for file and review changes. They are excluded from managed WIP grants on the next applied sync. Existing SMB permissions outside the managed sync require separate administration. IDZ, IDP and PZR are optional templates. **Use in another stage** on a shared or published revision lets a coordinator pin a reference in the target stage's project information, or start a separate registered WIP document with a verified copy. The source remains recorded on its card. Source access is rechecked when following a link.

## Construction and models

**Construction site** shows only current PZI releases explicitly authorized for construction. Each such revision has a downloadable QR code in its review details. Use a configured public HTTPS base URL reachable by the field team before printing. The code targets a sign-in protected check of that exact revision. A superseded code warns and points to the current authorized revision if one exists. Verification requires a connection. No outdated document download is granted by a QR link.

Open an IFC or single-model IFCZIP from WIP or a revision. The local web-ifc and Three.js viewer supports orbit, zoom, element selection, property sets, axis sections, and additional accessible shared or published layers in the same stage. Layers assume compatible project coordinates. The browser needs WebGL 2 and sufficient memory. Compressed models are limited to 256 MiB uncompressed. Run `npm run build:ifc` after updating the viewer sources or dependencies. Serve JavaScript modules and WASM from the same origin. Run `node tests/ifc.mjs` to check geometry and properties.

Colours are always enhanced. **Show edges** is on by default. **Translucent** can be combined with edges and a section. Choose X, Y or Z, adjust the section position and reverse the direction to see the other side.

Frame the model before choosing **Distance** or **Area**. The camera stays fixed while measuring. The pointer snaps to visible vertices (square) and edge midpoints (triangle), even when edges are hidden. Elsewhere it picks the surface under the pointer. Select two points for a 3D distance in metres. For an area in square metres, select corners in order on one plane, then click the first point, press Enter or select **Finish**. The outline may be concave and must not cross itself.

**Undo** removes the last point or the last completed measurement. Esc cancels the current outline and returns to orbit, keeping completed measurements. **Clear** removes all measurements and exits measuring. Measurements are temporary and reset when the set of visible models changes.

Select **Walk** or press **R** to start 1.65 m above the nearest surface below the camera, or above project elevation zero if no surface is found. During a walk, **R** resets only the eye height, preserving the direction and tilt of the view.

Click a visible floor to move towards it. Drag to look around. Move with WASD or the arrow keys, hold Shift to move faster and use Q to raise or E to lower the camera. Touch controls are also available. Walking follows floors and climbs steps up to 40 cm. Doors, windows and their nested IFC parts remain visible and allow passage. Align the camera with the opening to cross a window sill. The viewer also recognises horizontal sills in walls exported as proxies without a separate window. Solid walls and lintels still block movement.

Select **Orbit** or press Esc to keep the current camera position and direction. Orbit pivots around the surface at the centre of the view, or 3 m ahead if the centre is empty. **Default view** frames all visible models and restores the original field of view.

## Development

Run `npm ci` at the application root. Rebuild changed assets with `npm run build:css`, `npm run build:ifc`, `npm run build:markdown` or `npm run build:review`. Run `npm test` and `composer test` after rebuilding. The review tests exercise the deployed bundle in `webroot/js/annotations.js`.

To add a file format, implement `ViewerInterface` in `src/Lib/Viewer`, add a CakePHP element and register the viewer in `ViewerRegistry`. Implement `ThumbnailInterface` for server-rendered thumbnails. Implement `AnnotatableInterface` to validate anchors and describe them in BCF. The protected revision path determines which validator runs. Unsupported files still allow downloads and ordinary discussions.

Mark the editor workspace with `data-review-workspace` and the interactive surface with `data-review-surface`. The controller in `resources/review` attaches `reviewNotes` on review pages. Canvas viewers can use the sheet or model adapters in `resources/viewer/pins.mjs`. Other viewers call `reviewNotes.ready(adapter)` once they can draw, highlight and show annotations. See `resources/markdown/viewer.mjs` for a text selection example. Permissions, workflow transitions and event history live in `src/Lib/Review`.
