# Content Retention

Old content of a space is listed as due for deletion. The space
administrators keep what should stay, and the rest is deleted the normal way
of HumHub after a notice period.

## Why this module

HumHub keeps content forever. Many spaces need the opposite: old content
should leave the platform after a while (data minimisation, storage), but
only after the people responsible for the space had the chance to look at it.

## Features

- **A module of the space.** Space administrators enable it in their space,
  or the system administrators set it to *Always activated* for every space
  in *Administration → Modules*, which gives the whole network one policy.
- **Notice period.** Old content is not deleted at once: it is listed on the
  page *Due for deletion* of the space, visible to its administrators only,
  and stays visible to everybody else as before. The administrators get a
  notification and can keep any content with one click.
- **Checked again, then deleted the normal way.** At the end of the notice
  period the content is checked again and deleted exactly as when a user
  deletes it. HumHub then purges it with its comments, likes, files (also on
  disk), activities and notifications; a recycle bin module, where there is
  one, can keep it longer. The module never deletes anything with SQL.
- **Limits.** The system administrators set the defaults and the limits:
  lowest and highest age, shortest notice period, content types. Each space
  chooses its own values within them.
- **Conservative checks**, when content is listed and again before it is
  deleted: pinned, reported, archived (optional) or protected-topic content,
  content linked from other posts, comments, messages or pages, files used as
  gallery covers, structural types (folders, galleries, pages, wiki pages)
  and content edited, commented or liked in the meantime are kept.
- **Simulation mode** by default, a preview of what the rule would do, and a
  mode that only lists and never deletes.
- **Log** of what happened to the listed content (type, space, outcome, size
  of the files; never the text), with automatic deletion.
- **Statistics** per month and per run, and warnings when the cron jobs stop
  or content cannot be deleted.
- Console commands for simulation, run, keep and status.
- English, Italian, German, French, Spanish, Portuguese and Chinese
  (simplified).

## Personal data

The module stores no text of the content. Its tables hold:

- for each listed content: its id, type and space, the dates it was listed,
  notified and deleted, its outcome, the number and size of its files and,
  when a space administrator kept it or allowed it again, the **id of that
  user** (`updated_by`, shown in the *Kept* tab of the space and in the log);
- the runs of the module, with their counters;
- the outcome of the checks of each content, to check it again later.

When the settings are saved, the id of the administrator who saved them is
written to the HumHub log (category `content-retention`, level info).
Uninstalling the module drops its tables.

See `INSTALLATION.md` and `MANUAL.md`, and `DEVELOPER.md` for how the module
works, what happens in every situation and how to run the tests.
