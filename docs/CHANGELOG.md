Changelog
=========

1.0.0 (December 3, 2026)
------------------------
First version.

- **Age rule, in steps:** content older than a configurable age (from its creation or its last activity) is moved to the trash of the module, where it is hidden from streams and search at once and can be restored. After its days in the trash it is checked again and handed to HumHub, which deletes it at its next daily run with its comments, likes, files, activities and notifications. The module never deletes content itself.
- **Scope:** content types, all or selected spaces, spaces never touched, user profiles, archived content.
- **Conservative checks:** pinned, reported, archived content, protected topics, content referenced by other content or comments (permalink and page URL), new comments while in the trash, structural content types (folders, galleries, pages, wiki pages). Content kept by a check is checked again after about a month, or right after the settings are saved.
- **Content deleted by users** can stay in the same trash for a configurable number of days and be restored from the Trash tab, instead of being purged at the next daily run of HumHub.
- **Modes:** simulation (the default), trash only (never delete), trash and deletion. A preview shows what the rule would do now, with a summary: content and files it would move to the trash, content the next daily run hands to HumHub, the space freed and the date of the next daily run of HumHub.
- **Statistics:** every run is recorded with its counters and duration; totals per month, reasons why content was kept, space freed. Warnings when the cron jobs or the purge of HumHub do not run, when a run fails or is slow, and when content cannot be handed over.
- **Safe by design:** moving content to the trash and handing it to HumHub lock the content row and leave alone content changed in the meantime (a restore during the checks wins); an error keeps the content hidden in the trash and it is tried again later; disabling the module empties its trash, putting old content back as it was.
- **Log** of the content that left the trash, filtered by status and reason, without the text of deleted content; changes of the settings are logged.
- **Settings page** that explains the steps and the setting behind each one, a summary that follows the fields while they change, and a button that puts back the default values.
- Console commands (`content-retention/simulate`, `run`, `status`, `restore`).
- Translations: English, Italian, German, French, Spanish, Portuguese and Chinese (simplified).
