# Design

This document explains how the module deletes content and why it was built
this way. It is meant for developers and for operators who must approve the
module before enabling it. Every single situation, with how it is verified,
is listed in [CASES.md](CASES.md).

> **Terms.** The pages of the module call the state 110 of the module the
> **trash** (tab *Trash*); this document uses its internal name,
> **quarantine**. "HumHub trash" here means the deleted state 100 of
> HumHub, which has no page and is purged at every daily run: the pages of the
> module call it "handed to HumHub for deletion".

## How HumHub deletes content (1.19)

- Deleting a content from the user interface is a **soft delete**: the
  `content.state` column becomes `Content::STATE_DELETED` (100) and the
  notifications about the content are deleted. Nothing else changes.
- The daily cron job queues `PurgeDeletedContents`, which calls
  `ContentActiveRecord::hardDelete()` on **every** content in state 100. There
  is no waiting period: deleted content is gone at the next daily run.
- `hardDelete()` deletes the record; event handlers of the core then delete
  what belongs to it: comments (with their replies and files), likes, files
  (database row, stored file, variants, `file_history`), activities,
  notifications, mentions, follows, tag relations (foreign key), reports of the
  reportcontent module (foreign key), the search index entry and the record map.
- Files are deleted record by record: the file module listens to the
  deletion of **any** record (`file/Events::onBeforeActiveRecordDelete`) and
  deletes the files attached to it (`object_model`/`object_id`). Deleting the
  post deletes its files; deleting each comment (done by the comment module
  first) deletes the files of the comment. `File::beforeDelete()` empties the
  storage folder of the file (original and variants) and deletes its
  `file_history` rows. Verified on the storage by
  `testPurgeDeletesFilesOfPostAndCommentsFromDatabaseAndStorage`.
- `File::beforeDelete()` deletes the stored file before the database row,
  outside of any transaction: a failed deletion can leave the row without its
  file. The module does not make this worse, but cannot avoid it either.
- Some references have no foreign key and are not cleaned by HumHub: links to
  a content or a file written in the text of other posts, comments or
  messages (`file-guid:` links, permalinks), the cover image of a gallery
  (`thumb_file_id`). Deleting the target leaves a broken link.
- When a space is deleted, its content is soft-deleted, then the space row is
  deleted and `content.contentcontainer_id` becomes NULL. A content without a
  container is visible to every logged-in user (`Content::canView()`): such
  content must never be restored.
- `Content::save()` refreshes `stream_sort_date` on every save, and
  `ActiveRecord` refreshes `updated_at`/`updated_by`; HumHub shows a content as
  edited when `updated_at` differs from `created_at`. A change of state made
  with the state service would move an old post to the top of the stream and
  mark it as edited by whoever ran the module, so the module puts these three
  attributes back after each change of state.
- `content.state` is a signed `TINYINT`: a module state must stay below 128,
  or MySQL silently stores 127.

## Strategies considered

| Strategy | Verdict |
|---|---|
| **A. Quarantine state** (chosen). A content state of the module (110; `content.state` is a signed TINYINT, so it must stay below 128), registered with `ContentStateService::EVENT_INIT`. Content in this state is hidden like deleted content (streams, queries and search only return published content) but the core purge job, which only takes state 100, leaves it alone. When the waiting period is over the module hands the content to the HumHub trash (state 100) and the core purge job deletes it. | Uses only public HumHub 1.19 APIs. The logical deletion can last as long as needed and is fully reversible. The module keeps its own table with the previous state, the dates and the outcome. |
| B. Keep state 100 and delay the core purge, by intercepting the `PurgeDeletedContents` job (`Queue::EVENT_BEFORE_PUSH` or `EVENT_BEFORE_EXEC` with `handled = true`) and replacing it with a version that waits N days. | Possible, but it changes a core job for every content, depends on the queue internals, and the date of the deletion is not stored by HumHub (`updated_at` changes for other reasons). Kept as a fallback for the trash feature if strategy A ever conflicts with another module. |
| C. Copy rows to archive tables, then delete them. | Rejected: every module has its own tables and relations; a copy would be incomplete, and restoring it would bypass HumHub. |
| D. SQL deletes in batches. | Rejected: leaves orphan comments, likes, files, activities and notifications (the IntegrityController would have to clean up). |
| E. A delayed queue job per content, scheduled at creation. | Rejected: a change of the settings would not apply to existing content, and millions of jobs would sit in the queue. |
| F. Use the `archived` or `hidden` flags as logical deletion. | Rejected: archived content stays visible with a filter, hidden content stays reachable through search and permalinks; both are used by HumHub for other purposes. |

## Lifecycle

1. **Selection** (daily run). An SQL query keeps the published content of the
   selected types, spaces and profiles, not pinned, not archived (optional),
   older than the age limit. The age is counted from the creation or from the
   last activity (the most recent of creation, edit, stream position and
   comments).
2. **Checks** (`VetoChecker`), run on each candidate. The content is kept when
   it is of a structural type, has a report, has a protected topic, is
   referenced from the text of another record (permalink or GUID of one of its
   files, in posts, comments, wiki pages, messages, custom pages) or used as a
   gallery cover, or when its record cannot be loaded. A check that fails with
   an error keeps the content. A reason to keep the content is remembered in
   `content_retention_check` and the selection skips it until it is due for a
   new check (30 days plus up to a quarter more, `Module::$recheckDays`); an
   error is remembered too, with a wait of 1, 2, 4… days. Saving the settings
   forgets only the reasons that depend on a changed setting (content types,
   archived content, protected topics) and the errors. This keeps
   the selection moving (it starts from the oldest id, and protected content
   would otherwise be checked again every day ahead of the rest) and runs
   the costly reference searches about once a month per content. Only
   reasons to keep content are stored, so at worst a content stays a little
   longer; the checks at hand-over time never use this table.
3. **Quarantine**. In one transaction the module reads the content row again
   with a lock (`SELECT … FOR UPDATE`), checks that its state is still the
   expected one and that it has no item in the quarantine, writes its row and
   changes the state to 110 through `ContentStateService::update()`, so the
   search index and the modules are told about the change.
4. **Hand-over to the HumHub trash** after the waiting period (mode "delete"
   only for the age rule). The checks run again, plus "new comments since the
   quarantine". When a check finds a real reason, the content goes back to
   its previous state (status `kept`). When a check fails with an error or
   its record cannot be loaded, it stays hidden in the quarantine (status
   `failed`, attempts counted) and is tried again after 1, 2, 4… days, at most
   30 apart (`Module::$maxRetryDays`), so that failing content never takes the
   places of the content that is due: an error must
   not publish content again, and the purge job of HumHub would delete only
   the content row and leave the record and its files orphaned. Otherwise the
   module takes a snapshot of the number and size of the files and sets the
   state to 100 (status `trashed`), keeping `updated_at`,
   `updated_by` and `stream_sort_date`.
5. **Deletion by HumHub** at the next daily run: `PurgeDeletedContents` calls
   `hardDelete()`, which deletes comments, likes, files, activities and
   notifications. The foreign key of the module table sets `content_id` to
   NULL; the next daily run of the module records the item as `purged`
   ("Deleted by HumHub") when the content row is gone (it does not rely on
   the foreign key). If somebody takes the content out of the trash in the
   meantime, the item becomes `restored` and the age rule leaves the content
   alone, as after a restore from the module page.

### Trash with a waiting period

With *Content deleted by users stays in the trash for (days)* above 0, a handler on
`SoftDeletable::EVENT_AFTER_SOFT_DELETE` moves every content deleted by a user
from state 100 to the quarantine, with the user who deleted it. After the
configured days it goes back to the HumHub trash, without the checks of the
age rule (the user asked for the deletion; this is what HumHub would have
done at the daily run after), and HumHub deletes it.

### Safety nets

- Content of a deleted space or user goes back to state 100 (handler on
  `EVENT_AFTER_DELETE` of spaces and users): HumHub purges it at its next daily run, and it
  can never be restored without its container.
- Disabling the module first puts every content of the quarantine back (age
  rule: previous state; trash: state 100). If that fails the module stays
  enabled. The uninstall migration then repeats this from the table of the
  module, before dropping it, and turns any content left in state 110 that
  the table does not know into a draft (kept, visible to its author only).
- A mutex prevents two runs at the same time; each run handles at most
  *Most content handled per daily run* items for marking and for the
  hand-over to the trash.
- The log keeps the type, id, space, dates, outcome and size of the files,
  never the text of the content.
- Every run is recorded in `content_retention_run` with its counters, the
  reasons content was kept and the error, if any. The module page shows a
  warning when the last run is more than two days old, failed or took more
  than 30 minutes, when the module never ran two days after its
  installation (date of its first migration), when
  content handed to the HumHub trash was not deleted after two days, and
  when content could not be handed over for three runs or more.

### Tables

| Table | Content |
|---|---|
| `content_retention_item` | One row per content handled: the quarantine while the status is `quarantined`/`failed`, then the log. Foreign key on `content` with SET NULL, so the log survives the content. |
| `content_retention_check` | Content kept by a check of the age rule, with the reason and the date of the next check. Foreign key on `content` with CASCADE. |
| `content_retention_run` | One row per run, kept `Module::$runHistoryDays` (730 by default, at least as long as the log) for the statistics. |

The tables are created without explicit table options: HumHub 1.19 creates
them with the collation of the `user` table (`Migration::createTable()`).

The module uses no SQL function of a specific database: queries go through
the query builder of Yii (`upsert()` included), and the totals per month of
the statistics are grouped in PHP. Only the tests use `SET
FOREIGN_KEY_CHECKS` (MySQL/MariaDB), to simulate a missing foreign key.

## Decision: HumHub performs the final deletion

The module never calls `hardDelete()` itself. When the waiting period is
over it puts the content in the HumHub trash (state 100), and the daily
`PurgeDeletedContents` of HumHub deletes it like any content a user deleted.

Why:

- Content leaves the state only the module knows as soon as its waiting
  period is over: if cron jobs stop, the module folder is removed or the
  module breaks later, nothing stays blocked in the quarantine except what
  is still waiting.
- The deletion is exactly the one of HumHub, with whatever future versions
  add to it.
- The only cost is a delay of at most one day, and the outcome is no longer
  seen directly: the module checks the next day whether the content row is
  gone (`confirmDeleted()`).

Content stays hidden without being deleted only in the *Move to the trash
only* mode (by design) and when its record cannot be loaded (status
*failed*, on purpose, see above).

## Space reclaimed

Files are removed from the storage when HumHub deletes the content. The database does not
give space back to the file system by itself (InnoDB): run
`OPTIMIZE TABLE` on the large tables (`content`, `comment`, `file`,
`activity`, `notification`) in a maintenance window if needed. Deleted data
stays in the backups for as long as the backups are kept.

## Not covered yet

Messenger conversations (not content), old file versions (`file_history`),
old activities and deactivated accounts. Each needs its own analysis.
