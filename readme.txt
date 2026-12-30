=== holMedia Press Desk ===
Contributors: holmedia
Tags: press release, newsroom, public relations, chatgpt, media kit
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create professional press rooms, manage press releases and client approvals, and connect your WordPress newsroom to ChatGPT.

== Description ==

Press releases should not live in email threads, shared documents and screenshots of "approved" messages.

holMedia Press Desk gives every client a professional press room on your WordPress site. Clients review private drafts, approve the exact version that goes out, and your publisher releases it to a public newsroom with the media kit attached.

Install the plugin, connect your clients, then publish. Connecting ChatGPT is optional.

= What you can do with Press Desk =

* Give each client a branded press room and public newsroom, with its own name, logo, accent color and media contact
* Share private drafts, images and PDFs with client reviewers, who see only their own rooms
* Collect client approval of the exact version that goes out. Any later change needs a new approval
* Publish only approved releases, through the normal WordPress editorial checks
* Attach a media kit to each release: images, PDFs and video links with captions, credits and rights confirmation
* Correct a published release in place, with a preview, a full revision history and the same approval safeguards
* Optionally connect ChatGPT to draft releases and request client review in the rooms you choose

Everything above works on your own site, with unlimited client rooms, reviewers and releases, and no account.

= How it works =

1. **Install** holMedia Press Desk and add your newsroom details under Press Releases → Settings.
2. **Connect** your clients: create a press room for each client and invite their reviewers. Optionally, connect ChatGPT to the rooms you choose.
3. **Publish**: write the release, send it for client review, and publish the approved version to your newsroom.

= Who it helps =

**Businesses**
Your announcements deserve a real newsroom, not a blog category. Press Desk gives journalists one place for your releases, media kit and media contact, and keeps unapproved drafts private.

**PR agencies and consultants**
Client approvals get lost across email and chat, and every client wants their own branding. Press Desk gives each client a private review room and a branded public newsroom on one WordPress site, so you can offer press room hosting and approval management as part of your service.

**ChatGPT users**
If you already draft releases in ChatGPT, connect your press rooms and let ChatGPT create the draft, attach media and request client review. Approval always stays with your client, and publication stays with you.

= Control and security =

* Client reviewers see only the rooms assigned to them. Drafts, private images and PDFs are never public.
* Only a publisher can release, and only the version the client approved.
* ChatGPT can never approve on behalf of a client or commit a published correction.
* ChatGPT reaches only the rooms you select, as the WordPress user who approved access, with that user's current permissions.
* Nothing is sent to holMedia or OpenAI unless the site owner connects ChatGPT.

= ChatGPT connection and access =

The plugin is free from WordPress.org and updates through the native WordPress.org updater. Every local feature is included, with no limits.

The optional ChatGPT connection runs through holMedia Central and needs a holMedia account. Complimentary access is currently available. Your access level sets how many client rooms and WordPress sites can be connected to ChatGPT at the same time. It never limits the local features. ChatGPT itself is provided by OpenAI and depends on your OpenAI plan and workspace settings.

Privacy: https://software.hol.media/press-desk/privacy/
Terms: https://software.hol.media/press-desk/terms/

== External services ==

Press Desk works without any account. Nothing is sent to holMedia or OpenAI when you activate the plugin, create rooms, review, approve or publish.

= holMedia Central and ChatGPT =

Only if a site owner uses **Press Releases → Connect ChatGPT**, the plugin connects to:

* **holMedia Central**, https://software.hol.media, which provides the holMedia account, connection allowances, ChatGPT authorization and request routing.
* **ChatGPT / OpenAI**, https://chatgpt.com/, which reaches your site only through holMedia Central and only after you approve access.

Exactly what is sent, and when:

* **Connect**, when the owner enters a one-time pairing code. Sent to `https://software.hol.media/press/pairing/redeem`: the pairing code, this site's URL, a random installation ID and the keys of the selected client rooms (for example `client-12`). Room names and content are not sent.
* **Update connected rooms.** Sent to `https://software.hol.media/press/rooms`: the installation token, site URL, installation ID and the selected room keys.
* **Approve ChatGPT access**, when the owner enters a one-time consent code. Sent to `https://software.hol.media/press/editorial/bind`: the consent code, site URL, installation ID, a client ID, the selected operations and a refresh credential.

Each of these requires a signed-in Press Desk owner, a valid WordPress nonce and an explicit form submission. The origin is fixed, HTTPS certificates are verified and redirects are not followed.

After consent, holMedia Central calls this site's `/wp-json/holmedia-press-desk/v1/` endpoints to obtain short-lived access and run the operations ChatGPT requests. Results can include release titles, text, dates, topics, client room names, review status and feedback, reviewer display names, private media metadata and publication receipts. They are returned through holMedia Central to ChatGPT. The plugin sends no telemetry and loads no remote code.

* holMedia Press Desk privacy policy: https://software.hol.media/press-desk/privacy/
* holMedia Press Desk terms: https://software.hol.media/press-desk/terms/
* OpenAI privacy policy: https://openai.com/policies/privacy-policy/

= YouTube and Vimeo video embeds =

A release's media kit can include a video link. Only if a publisher adds a YouTube or Vimeo link, the published release and its private review and editing pages embed that video in a player from the provider:

* **YouTube**, embedded from `https://www.youtube-nocookie.com/embed/` (YouTube's privacy-enhanced mode). When a visitor views the release, their browser loads the player from YouTube, which receives the visitor's IP address, browser details and the video ID. Google terms: https://www.youtube.com/t/terms · Google privacy policy: https://policies.google.com/privacy
* **Vimeo**, embedded from `https://player.vimeo.com/video/`. When a visitor views the release, their browser loads the player from Vimeo, which receives the visitor's IP address, browser details and the video ID. Vimeo terms: https://vimeo.com/legal/terms · Vimeo privacy policy: https://vimeo.com/legal/privacy

The plugin itself does not contact YouTube or Vimeo. Releases without a video link load nothing from either service. Kickstarter video links are shown as links and are not embedded.

== Security and data ==

* **Room scope enforced twice.** ChatGPT reaches only rooms that the site owner selected and that holMedia Central allows for your access level. The site enforces its own selection on every request, whatever Central sends.
* **Operations follow WordPress roles.** Every ChatGPT operation runs as the WordPress user who approved access, with that user's current capabilities. Client reviewers can never grant ChatGPT access.
* **Short-lived credentials.** Access tokens expire after one hour. Refresh credentials expire after 30 days and are single-use. Both are stored only as SHA-256 lookup keys.
* **Disconnecting revokes everything.** Disconnecting on the site revokes every ChatGPT credential at once; releases, rooms and approvals are unchanged. Disconnecting in your holMedia account also releases the connected room and site allowance.
* **Reduced access keeps your content.** If your connection allowance is reduced or ends, the oldest connected sites and rooms keep ChatGPT access up to the new limit. Nothing on your site is deleted, unpublished or changed.
* **Private files are encrypted.** Unpublished review files are stored in a randomly named folder inside your uploads directory, encrypted with a per-site key kept in the database, and delivered only to signed-in users assigned to the room. Back up the database together with uploads to keep them readable.
* **Access requests are rate-limited.** The public access request form accepts 3 requests per connection per day and 20 in total per hour, and queues at most 250 pending requests. Pending requests are never dropped. During a flood of requests the hourly limit can delay genuine requests until the next hour; the form then asks visitors to try later, and they can still use the media contact.
* **Uninstalling removes only credentials.** Uninstalling removes the connection credentials and retires them permanently. Releases, rooms, reviewers, approvals, history, files and settings remain.

== Installation ==

1. **Install.** Install and activate holMedia Press Desk from Plugins → Add New, or upload the ZIP. Open Press Releases → Settings and enter your organization name, newsroom name and media contact.
2. **Connect your clients.** Under Press Releases → Clients, create a press room for each client. Add each client reviewer as a WordPress user with the Client Reviewer role, assigned to their room.
3. **Publish.** Write a release, assign its room and save it as Pending Review. The client reviewer approves it, and your publisher publishes it to the newsroom.
4. **Optional: connect ChatGPT.** Open Press Releases → Connect ChatGPT and follow the three steps there with your holMedia account.

== Frequently Asked Questions ==

= Do I need a holMedia account? =

No. Every press desk feature works on your site without an account, with no limit on rooms, reviewers or releases. An account is needed only for the optional ChatGPT connection.

= Do I need ChatGPT? =

No. ChatGPT is an optional way to draft and manage releases. Press Desk is a complete press room and approval workflow without it.

= Does the ChatGPT connection cost anything? =

Complimentary access is currently available. ChatGPT itself is provided by OpenAI under your own OpenAI plan.

= What does the connection allowance limit? =

Only how many client rooms and WordPress sites are connected to ChatGPT at the same time. You can create any number of rooms locally.

= Can ChatGPT publish without my client's approval? =

No. Publication requires a valid client approval of the exact current version, the owner setting that allows ChatGPT publication, and a two-step publication plan.

= Can a client reviewer see another client's releases? =

No. Reviewers see only releases whose rooms are all assigned to them.

= Can I fix a release after it is published? =

Yes. The site owner edits the full article, previews the exact change and publishes it. The public URL and media stay the same, the previous version is kept in the revision history, and the approval record is reissued for the new version. Reordering whole sections is also available as an option.

= I used holMedia Press Room, Press Center Experience or holPress Media Package. =

Press Desk replaces those plugins and keeps their existing releases, approvals, media and public URLs. Deactivate them before activating Press Desk. On activation, releases and client rooms move to Press Desk's own post type and taxonomy. IDs, approvals and URLs do not change.

Private files are copied into encrypted storage automatically only from folders the site recorded: the folder saved in Press Desk's settings, the `HMPD_PRIVATE_DIR` constant, or an `hmpd-private` folder inside uploads. Press Desk never searches for other folders. If your earlier private folder is anywhere else, record it before upgrading with `wp option update hmpd_private_dir_sources '["/path/to/folder"]' --format=json`, or afterwards with `wp press-desk upgrade migrate --from=/path/to/folder`. Originals are never moved or deleted, and until every file is copied and verified, files are still read from the recorded folder.

`wp press-desk upgrade rollback` reverses the identifier change for content that existed before the upgrade, removes the prefixed copies of the review records, and points 1.0.1 back at its original folder. It refuses to run while files added under 1.0.2 exist only in encrypted storage, unless you export them first or pass `--force`. Then install 1.0.1; requests served before that do not migrate again. To stay on 1.0.2 instead, run `wp press-desk upgrade migrate`.

= Where is the source, and how is the plugin built? =

The plugin is the source. Every PHP, JavaScript and CSS file in the installed plugin is the human-readable source. Nothing is compiled, minified or generated by a build step, so there is no separate source archive and no build tool to install.

The WordPress.org package is a ZIP of that same directory. The release script copies `plugin/holmedia-press-desk`, removes `.DS_Store` files, sets a fixed timestamp, and writes `holmedia-press-desk-<version>.zip` with a sorted file list. Unzipping the package yields the same files.

= Which names does a new site use? =

A new installation registers the `hmpd_client_reviewer` role, the `hmpd_review_client` capability, the `[hmpd_pressroom]` shortcode, and stores review records under `_hmpd_` meta keys. Form nonces use `hmpd_` actions.

Sites upgraded from Press Desk 1.0.1 or the earlier Press Room plugins keep working. Existing `_hm_` records are still read, the existing `hm_client_reviewer` role and `hm_review_client` capability still grant reviewer access, and `[hm_pressroom]` stays registered only when that shortcode was already in use. Each new `_hmpd_` write is also copied to the matching `_hm_` key so a rollback to 1.0.1 can still read approvals and assets. Those legacy names are compatibility reads and copies, not names a new installation registers.

= How are updates delivered? =

Through the native WordPress.org updater.

== Screenshots ==

1. Private client review with exact-version approval.
2. Publisher checklist and controlled publication.
3. Client newsroom with independent room branding.
4. Media kit with captions, credits and rights confirmation.
5. Connect ChatGPT: select client rooms and approve operations.

== Changelog ==

= 1.0.2 =
* Security: private review files are stored only in a randomly named folder inside the uploads directory, encrypted at rest, and served only through signed-in, room-scoped routes. Confidentiality no longer depends on .htaccess rules, file names or web server responses.
* Security: existing private files and quarantine copies in recorded folders are copied into the new storage with SHA-256 verification; originals are left in place for rollback and nothing new is written to earlier locations. Folders that were never recorded are migrated only when configured (see FAQ).
* Security: decrypted working copies are created only in the system temporary directory, never in uploads or wp-content, and are removed when the request ends, including after errors.
* Fix: the upgrade runs in one request at a time, and the per-site encryption key and storage folder are created atomically, so concurrent first requests cannot replace them.
* Security: publication checks every selected file before any becomes public, and removes files copied by a failed attempt.
* Security: reviewers in a paused organization can no longer send feedback or approve releases or corrections through any route, and releases in a paused organization cannot be published.
* Security: room accent colors are validated at output.
* Fix: `wp press-desk media import` keeps backslashes and structured values in rewritten metadata.
* Fix: the access request form limits repeated requests per connection and per hour, and a full queue refuses new requests instead of dropping pending ones. No IP addresses are stored.
* Releases and client rooms now use the `hmpd_release` post type and `hmpd_client` taxonomy. Public URLs, IDs, approvals and revisions are unchanged; `wp press-desk upgrade rollback` reverses the change for content that existed before the upgrade.
* `wp press-desk upgrade migrate --from=<dir>` migrates private files from an earlier location that was never recorded in the database, and records it so rollback can return 1.0.1 to it.

= 1.0.1 =
* Security: only an assigned client reviewer can approve a release or a correction. Site owners and operators can no longer approve on a client's behalf.
* Security: corrections to a published release need the client's approval before they go live; the published version stays unchanged until then.
* Security: approval is checked again at the moment a scheduled release publishes, including scheduled, REST, XML-RPC and admin publication.
* Security: media excluded from a release's media kit is never shown in the newsroom, gallery, PDF links, API or downloads.
* Security: private review files and their metadata are hidden from the Media Library, REST API and other users, and stay private when a release is unpublished or deleted.
* Security: private files are stored only where the plugin can verify they are not publicly reachable; uploads stop with a clear message otherwise.
* New: `wp press-desk exposure audit` reports releases and files affected by the 1.0.0 issues, read-only. `wp press-desk exposure contain` and `revert` provide reversible containment. Nothing is deleted.
* Shortcode renamed to `[hmpd_pressroom]`. Existing pages using the previous name keep working.
* Code quality: scripts and styles are enqueued, JavaScript and CSS are shipped as readable source, functions use the `hmpd_` prefix, and output buffers are closed explicitly.

= 1.0.0 =
* First public release. Consolidates holMedia Press Room, Press Center Experience and holPress Media Package.
* Client press rooms with independent branding, private review and exact-version client approval.
* Media kits with captions, credits, rights confirmation and integrity checks.
* Published releases open in a full-article editor with preview, revision history and reissued approval. Section reordering is optional.
* `wp press-desk media export|import` moves private review files and published release media between sites, verified by SHA-256.
* Optional ChatGPT connection through holMedia Central: room selection at pairing, owner consent, 11 room-scoped tools. ChatGPT publishes only client-approved versions, behind an owner setting and a two-step plan.
* Uninstall retires connection credentials and keeps all content.

== Upgrade Notice ==

= 1.0.2 =
Security release. Private review files in recorded folders move to encrypted uploads storage and publication becomes all-or-nothing. If your private folder was never recorded, configure it before upgrading (see FAQ). Releases, approvals, media and public URLs are preserved.

= 1.0.1 =
Security release. Required: approvals must come from the assigned client reviewer, excluded media is never published, and private review files are protected. Existing releases, approvals and media are preserved.

= 1.0.0 =
First public release. Sites moving from holMedia Press Room, Press Center Experience or holPress Media Package keep every release, room, reviewer and media file.
