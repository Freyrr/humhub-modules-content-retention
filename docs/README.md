# Content Retention

Retention rules for HumHub content, built to never break the data of the
platform.

## Why this module

HumHub keeps content forever, and deleted content is purged at its next
daily run with no way back. Many operators need the opposite on both sides:

- old content should leave the platform after a while (data minimisation,
  storage), but only after someone had the chance to look at it;
- deleted content should stay recoverable for some days (a moderator's
  mistake, evidence that must be saved first).

## Features

- **Steps.** Old content is first moved to the **trash of the module**: it is
  hidden from streams and search at once and can be restored with one click.
  After its days in the trash it is checked again and handed to HumHub, which
  deletes it at its next daily run.
- **Deletion by HumHub.** The module never deletes anything itself: the
  daily purge of HumHub deletes the content with its comments,
  likes, files (also on disk), activities, notifications, mentions and tags.
  No SQL deletes, no orphans; content whose record cannot be loaded is never
  handed over.
- **Conservative checks**, run when content is selected and again before it is
  handed to HumHub: pinned, reported, archived (optional) or protected-topic content,
  content linked from other posts, comments or messages, files used as gallery
  covers, structural types (folders, galleries, pages, wiki pages) and content
  with new comments are kept.
- **Scope**: content types, all or selected spaces, spaces never touched, user
  profiles. Age counted from the creation or from the last activity.
- **Content deleted by users** can stay in the same trash for a number of
  days and be restored from the module page, instead of being purged at
  the next daily run of HumHub.
- **Simulation mode** by default, a preview of what the rule would do, and a
  "trash only" mode that never deletes anything automatically.
- **Log** of every content that left the trash (type, space, outcome,
  size of the files; never the text), with automatic deletion.
- **Statistics** per month and per run, and warnings when the cron jobs or
  the purge of HumHub stop or a content cannot be handed over.
- Console commands for simulation, run, restore and status.
- English, Italian, German, French, Spanish, Portuguese and Chinese (simplified).

See [INSTALLATION.md](INSTALLATION.md), [MANUAL.md](MANUAL.md),
[CASES.md](CASES.md) for what happens in every situation, and
[DESIGN.md](DESIGN.md) for how deletion works in HumHub and why the module
works this way.
