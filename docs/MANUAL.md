# Manual

## How it works

1. Every day the module looks, in each space that uses it, for content older
   than the age set for the space. Content that passes the checks is
   **listed as due for deletion**. Nothing changes for the users: the content
   stays where it is, visible as before.
2. The administrators of the space get a notification, at most once a week,
   and find the list in the space menu, under *Due for deletion*. They can
   **keep** any content: it is never listed again. The notice period starts
   with the notification; a reminder follows three days before the deletion.
3. At the end of the **notice period** the content is checked again. Content
   kept, edited, commented, liked, pinned or linked in the meantime stays; the
   rest is **deleted the normal way of HumHub**, as when a user deletes it.
4. HumHub purges deleted content at its next daily run, with its comments,
   likes and files. A recycle bin module, where there is one, can keep it
   longer.

HumHub runs its daily jobs once a day, at the time of the parameter
`dailyCronExecutionTime` (18:00 by default). The page of the space and the
preview show the date of the next run.

## Enabling it

- **In one space:** a space administrator enables *Content Retention* in
  *Space → Settings → Modules*.
- **In every space:** a system administrator sets the module to *Always
  activated* for spaces in *Administration → Modules*. The spaces cannot turn
  it off, and the same limits apply to all of them.

User profiles are left out.

## Global settings

*Administration → Modules → Content Retention → Configure* (system
administrators only).

| Setting | Default | Description |
|---|---|---|
| Mode | Simulation | *Simulation*: nothing is listed or deleted. *List only*: content is listed, never deleted. *List and delete after the notice period*. |
| Age at which content is listed | 365 days | The default of the spaces. |
| Notice period before the deletion | 30 days | The default of the spaces. |
| Content types | Post | The types the spaces may choose. Folders, galleries, custom pages and wiki pages can never be chosen. |
| Lowest age a space may choose | 90 days | At least 30. |
| Highest age a space may choose | 0 | 0: no maximum. |
| Shortest notice period a space may choose | 14 days | At least 7. |
| Count the age from | The last activity | The most recent of creation, edit, comments and likes; or the creation only. |
| Keep archived content | yes | |
| Topics that protect content | — | Comma-separated topic names. |
| Most content handled per space and daily run | 200 | Advanced. For the listing and for the deletion, separately. |
| Keep log entries for | 180 days | Advanced. |

When the mode changes to *List and delete*, the content listed until then
gets a full notice period from that day, and the space administrators are
notified again.

## Settings of a space

On the page *Due for deletion* of the space, tab *Settings*, the space
administrators choose the age, the notice period and the content types,
within the limits above. Until they change them, the space follows the
global defaults, also when these change. A value equal to the one of the
platform follows it too: a space that changes only the age still follows
the notice period and the content types. With *Always use these values* the
space keeps all its values when the platform changes, within the limits of
the platform. *Use the values of the platform* goes back to the defaults.

A change applies from the next daily run; content already listed keeps its
date.

## Checks

A content is not listed, and is kept at the end of the notice period, when:

- it is pinned, or archived (if *Keep archived content* is on);
- it has a report of the Report Content module, open or not;
- it has one of the protected topics;
- its page URL (the link users copy from the browser), its permalink
  (`/content/perma?id=…`), the link to one of its comments or the GUID of one of its files (or of the files of
  its comments) appears in the text of another post, comment, wiki page,
  message or custom page, or one of its files is the cover of a gallery;
- its record cannot be loaded (for example because its module is disabled);
- at the end of the notice period: it was edited, commented or liked since
  it was listed, or it no longer matches the rule of the space.

Every run also takes out of the list the content that is no longer due:
edited, commented or liked since it was listed, out of the rule, deleted,
unpublished or moved to another space.

Changing the mode stops a run that is deleting, at the next content.

A link in any text keeps the content, also in a private message or in a post
that is old itself.

**Activity.** With *Count the age from: The last activity*, a new comment, a
like (also of a comment), an edit or a new version of a file makes the
content new again: saving a content record, as a new file version does,
refreshes its dates.

**Folders.** Folders, galleries, custom pages and wiki pages hold other
content: they are never listed. A folder of the Files module whose files
were deleted stays, empty, until someone deletes it.

## The page of the space

*Due for deletion* lists the content of the space with the date it will be
deleted (in the mode that deletes) and a *Keep* button; *Keep selected*
keeps all the content chosen with the checkboxes. *Kept* lists the
content kept by the administrators, who kept it and when, with an *Allow
again* button: the content may then be listed again, with a new notice
period.

The text and the link of a content are shown only to administrators who may
see it in HumHub.

## Administration tabs

- **Spaces:** the spaces that use the module, with their age, notice period,
  number of content listed, failed and kept, and the next deletion (in the
  mode that deletes). No text of
  content is shown here.
- **Log:** what happened to the listed content (kept by the space, kept by a
  check, deleted, purged by HumHub, restored after the deletion…), filtered
  by status. Finished entries are deleted after *Keep log entries for*; the
  decisions of the spaces (kept, restored) stay as long as their content
  exists.
- **Statistics:** totals per month, the reasons content was kept in the last
  30 runs, and every run with its counters. The history of the runs is kept
  two years (`Module::$runHistoryDays`).

The **preview** shows what the rule would do now in every space that uses
the module. It changes nothing.

Above the tabs a warning appears when:

- the last run is more than two days old, or the module was installed more
  than two days ago and never ran: the cron jobs or the queue worker of
  HumHub do not run;
- the last run took longer than 30 minutes (`Module::$slowRunMinutes`);
- the last run failed, or was interrupted before its end;
- content could not be deleted for three runs or more;
- a space has listed content but no active administrator who could be told:
  nothing is deleted there until it has one.

## What is deleted

The module deletes content the normal way (`softDelete()`), as when a user
deletes it: notifications about it are removed and it disappears from
streams and search. HumHub purges it at its next daily run (`hardDelete()`),
with its comments and replies, likes, the files of the content and of its
comments (database and storage, with their variants and versions),
activities, mentions, follows, topic relations, reports and the search
index entry. Content taken back after the deletion (from a recycle bin, by
an administrator) is left alone from then on.

## Advanced options

Set in the configuration of the module (`common.php`):

| Option | Default | |
|---|---|---|
| `recheckDays` | 30 | Content kept by a check is checked again after this many days. Saving the settings checks again the content kept for a reason that depends on a changed setting (content types, archived content, protected topics). A check that failed with an error is tried again after 1, 2, 4… days, at most this many. |
| `runHistoryDays` | 730 | Days the history of the runs is kept. |
| `noticeIntervalDays` | 7 | The administrators of a space are told about newly listed content at most once in this many days. 1: every day. |
| `reminderDays` | 3 | They are reminded this many days before the deletion, at most once per `noticeIntervalDays`. 0: no reminder. |
| `maxRunMinutes` | 45 | A run stops after this many minutes and the next one goes on from there. Keep it below `longRunningJobTtr` of the queue module of HumHub (one hour). |
| `editedTextsSeconds` | 10 | While a run deletes, edited texts are searched for new links at most once in this many seconds. 0: before each deletion (slow on a large platform). |
| `slowRunMinutes` | 30 | A run longer than this is shown as a warning. |
| `maxChecksPerRun` | 5000 | Content checked by a run in all the spaces together. When it is reached, the next run goes on from the space where this one stopped. |
| `minHoursBetweenRuns` | 20 | A daily job queued less than this many hours after the last daily run is skipped (jobs left in a queue that was stuck). |
| `maxRetryDays` | 30 | Content that could not be deleted is tried again after 1, 2, 4… days, at most this many days apart. |
| `referenceColumns` | see `Module.php` | Text columns searched for references. |
| `structuralContentTypes` | see `Module.php` | Types that can never be chosen. |

## Console

```
php yii content-retention/status
php yii content-retention/simulate [--limit=50] [--space=<guid>]
php yii content-retention/run
php yii content-retention/keep <id>
```

`run` does what the daily cron job does; in the mode that deletes it asks for
confirmation (use `--interactive=0` in scripts).

## Limits

- User profiles, messenger conversations, old file versions, activities and
  accounts are not handled.
- References written in other modules' own text columns are only found in
  the columns listed in `Module::$referenceColumns` (configurable).
- The database does not shrink by itself after deletions; see the section
  *Space reclaimed* of `DEVELOPER.md`.

Every situation the module handles, and how each is verified, is listed in
the section *What happens when…* of `DEVELOPER.md`.
