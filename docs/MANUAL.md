# Manual

## How it works

The module works in steps:

1. Every day, old content that passes the checks is moved to the **trash of
   the module**: it disappears from HumHub at once and can be restored from
   the *Trash* tab. Content deleted by users goes there too, when *Content
   deleted by users stays in the trash* is more than 0.
2. It stays in the trash for the number of days set.
3. Then it is checked again: content referenced, pinned or commented in the
   meantime is put back, the rest is handed to HumHub for deletion.
4. HumHub deletes it for good at its next daily run, with its comments,
   likes and files.

HumHub runs its daily jobs once a day, at the time of the parameter
`dailyCronExecutionTime` (18:00 by default): first the purge of the HumHub
trash, then the run of this module. The *Trash* tab and the preview show
the date of the next one.

Internally the trash of the module is a content state of its own (110),
called *quarantine* in the code and in [DESIGN.md](DESIGN.md); HumHub's own
deleted state (100) has no trash page and is purged at every daily run.

## Settings

*Administration → Modules → Content Retention → Configure* (system
administrators only).

| Setting | Default | Description |
|---|---|---|
| Mode | Simulation | *Simulation*: the daily run moves nothing (the trash still works). *Move to the trash only (never delete)*: old content is hidden, never deleted automatically. *Move to the trash and delete after the waiting period*: old content is deleted after its days in the trash. |
| Move content to the trash after (days) | 365 | At least 30. |
| Count the days from | The last activity | The most recent of creation, edit, stream position and comments; or the creation only. |
| Content types | Post | Folders, galleries, custom pages and wiki pages can never be selected. |
| Spaces | None | *None*, *Selected spaces* or *All spaces*. |
| Spaces never touched | — | Excluded even with *All spaces*. |
| Also content of user profiles | no | |
| Keep archived content | yes | |
| Topics that protect content | — | Comma-separated topic names. |
| Old content stays in the trash for (days) | 30 | At least 7. |
| Content deleted by users stays in the trash for (days) | 0 | 0 keeps the HumHub behaviour (purged at the next daily run of HumHub). Applies to every content type and space. |
| Most content handled per daily run | 200 | For the moves to the trash and for the hand-over to HumHub, separately. |
| Keep log entries for (days) | 180 | |

## Checks

A content is never moved to the trash, and is put back instead of being
deleted, when:

- it is pinned, or archived (if *Keep archived content* is on);
- it has a report of the Report Content module, open or not;
- it has one of the protected topics;
- its page URL (the link users copy from the browser), its permalink
  (`/content/perma?id=…`) or the GUID of one of its files (or of the files of
  its comments) appears in the text of another post, comment, wiki page,
  message or custom page, or one of its files is the cover of a gallery;
- its record cannot be loaded (for example because its module is disabled);
- at deletion time: it got comments while in the trash.

The text search is deliberately broad: a false match keeps the content.

## Trash

Content in the trash is hidden from streams and search. Its author and the
space administrators can still open it with its permalink, as with
unpublished content. The *Trash* tab lists it with the reason (*Old content*
or *Deleted by a user*), the date it leaves the trash and a *Restore* button.
Restored content of the retention rule is never selected again. Moving content to
the trash and back does not change its position in the stream and does not
show it as edited.

HumHub itself never deletes content in the trash of the module. When its
days in the trash are over the daily run checks the content again and hands
it to HumHub for deletion; HumHub deletes it at its next daily run, and
the day after the log shows it as *Deleted by HumHub*. Once handed to HumHub it
can no longer be restored from the module. In *Move to the trash only* mode
old content stays in the trash until the mode changes.

Content deleted by users is not checked again: when its days in the trash
are over it is handed to HumHub in every mode, because the user asked for the
deletion (a report, for example, does not save it: nobody can see it while it
is in the trash). To keep it, restore it from the *Trash* tab before then. See
[CASES.md](CASES.md#3-the-quarantine) for every case.

## Log

The *Log* tab lists the content that left the trash, with its outcome
(restored, kept by a check, handed to HumHub, deleted by HumHub…), and can
be filtered by status and by reason (*Old content* or *Deleted by a user*).
It keeps the entries for the days set in *Keep log entries for*.

## What is deleted

The deletion is done by HumHub itself, by the daily purge of its trash
(`hardDelete()`): the
content, its comments and replies, likes, the files of the content and of its
comments (database and storage, with their variants and versions),
activities, notifications, mentions, follows, topic relations, reports and
the search index entry. Details and limits in
[CASES.md](CASES.md#4-deletion).

## Statistics and warnings

The *Statistics* tab shows the totals per month (content moved to the
trash, handed to HumHub, deleted by HumHub, restored, files
and space freed), the reasons content was kept in the last 30 runs and every
run with its counters. The history of the runs is kept two years
(`Module::$runHistoryDays`), longer than the log.

Above the tabs a warning appears when:

- the last run is more than two days old, or the module was installed more
  than two days ago and never ran: the cron jobs or the queue worker of
  HumHub do not run;
- the last run took longer than 30 minutes (`Module::$slowRunMinutes`):
  lower *Most content handled per daily run*;
- the last run failed;
- content handed to HumHub for deletion was not deleted by HumHub after two
  days;
- content could not be handed to HumHub for three runs or more.

## Advanced options

Set in the configuration of the module (`common.php`):

| Option | Default | |
|---|---|---|
| `recheckDays` | 30 | Content kept by a check is checked again after this many days. Saving the settings checks again the content kept for a reason that depends on a changed setting (content types, archived content, protected topics). A check that failed with an error is tried again after 1, 2, 4… days, at most this many. |
| `runHistoryDays` | 730 | Days the history of the runs is kept. |
| `slowRunMinutes` | 30 | A run longer than this is shown as a warning. The duration of every run is in the Statistics tab. |
| `maxRetryDays` | 30 | Content that could not be handed to HumHub is tried again after 1, 2, 4… days, at most this many days apart. |
| `referenceColumns` | see `Module.php` | Text columns searched for references. |
| `structuralContentTypes` | see `Module.php` | Types that can never be selected. |

## Console

```
php yii content-retention/status
php yii content-retention/simulate [--limit=50]
php yii content-retention/run
php yii content-retention/restore <id>
```

`run` does what the daily cron job does; in the "delete" mode it asks for
confirmation (use `--interactive=0` in scripts).

## Limits

- Messenger conversations, old file versions, activities and accounts are not
  handled.
- References written in other modules' own text columns are only found in
  the columns listed in `Module::$referenceColumns` (configurable).
- The database does not shrink by itself after deletions; see
  [DESIGN.md](DESIGN.md#space-reclaimed).
- Content still waiting in the trash of the module stays hidden without being deleted
  if the module folder is removed without disabling the module, or if the
  cron jobs stop.
- When the module is uninstalled, content that could not be put back through
  HumHub is put back by the uninstall migration with a direct database
  update, which skips the search index: if the HumHub log has a warning of
  the module about it, rebuild the index with `php yii search/rebuild`.
- Content whose record cannot be loaded is never handed to HumHub
  (status *Not handed to HumHub*). See
  [CASES.md](CASES.md#6-life-of-the-module).

Every situation the module handles, and how each is verified, is listed in
[CASES.md](CASES.md).
