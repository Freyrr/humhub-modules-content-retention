Changelog
=========

1.1.3 (December 23, 2026)
--------------------------
- Fix: in the list of notifications the small image of the space was drawn over the text of the notification.
- Fix: in a space whose administrators are all disabled nobody was told, but the content was deleted after the notice period. Now nothing is deleted there, the administration page shows a warning, and an administrator who comes later is told and gets the whole notice period.
- Fix: a link to a comment (its permalink, or the address of the space with `contentId` copied from the browser) did not keep the content.
- Fix: when the mode was changed to *List and delete* outside the settings page (console, configuration file, database), content listed before was deleted without a new notice period.
- Fix: a run went on deleting after the mode was changed; it now stops at the next content.
- Fix: content that was used again, deleted, unpublished or moved stayed in the list until the end of the notice period, and forever with *List only*. Every run now refreshes the list; deleted, unpublished and moved content is left out of the page, the menu and the notification at once.
- Fix: the decision to keep a content follows it when it is moved to another space, where it can be withdrawn.
- Fix: the *Spaces* tab showed the date of the next deletion also when nothing is deleted.
- Fix: error 500 of the administration page with a malformed status filter.

Update from 1.1.0, 1.1.1 and 1.1.2: no change of the database. The list, the
decisions of the spaces, the settings and the dates are kept; the first run
takes out of the list the content that is no longer due.

1.1.2 (December 21, 2026)
--------------------------
Suggestions of the review of 1.1.1 by the HumHub Marketplace.

- Fix: when the page of the module was opened from Space > Settings > Modules > Configure, the links to the next pages and the sorting of the lists opened the *Settings* tab.
- Chg: one notification per space: a new one replaces the earlier ones, which only repeated the current list.
- Chg: code that was not used removed.

1.1.1 (December 20, 2026)
--------------------------
- Fix: the notification to the space administrators always said "0 content" and never gave the deletion date: HumHub sends bulk notifications through the queue without their payload. The number of content and the first deletion date are now read from the list of the space when the notification is shown or mailed.
- Fix: the links to the next pages and the sorting of the lists *Due for deletion* and *Kept by the space* gave a 404, so the content after the first 25 could not be reached or kept. They now stay in the space and keep the other parameters of the page.
- Chg: the lists of the administration that share a page have their own sorting parameter.

1.1.0 (December 15, 2026)
--------------------------
The module works in the spaces, with a notice period and the normal deletion
of HumHub, as agreed with the reviewers of the Marketplace. Version 1.0.0 was
never published: there is no upgrade path from it.

- **A module of the space:** enabled by the space administrators, or by the system administrators for every space with *Always activated*. User profiles are left out.
- **Notice period:** old content is listed as due for deletion on a page of the space, for its administrators only, and stays visible as before. The administrators are notified and can keep any content; content they kept is never listed again, unless they allow it again.
- **Normal deletion:** at the end of the notice period the content is checked again and deleted the normal way of HumHub, as when a user deletes it; HumHub purges it at its daily run, or a recycle bin module keeps it longer. The module has no trash and no content state of its own any more.
- **Limits:** the system administrators set the defaults of the spaces and the limits they cannot go beyond (lowest and highest age, shortest notice period, content types); each space chooses its values within them.
- **Activity** also counts likes (of the content and of its comments). Content edited, commented or liked during the notice period is kept.
- Administration: tabs *Settings*, *Spaces*, *Log*, *Statistics*; the lists show no text of content.
- **Robust runs:** content is deleted only after its notice was sent to the administrators of the space; an error in one space does not stop the others; a run checks at most 5000 content in all the spaces together and the next one goes on where it stopped; daily jobs left in a stuck queue do not repeat the run.
- Fix: the text and the link of a content are shown only to administrators who may see it in HumHub, also in private spaces.
- Fix: content linked from a private message (Mail module) or from a custom page made from a template is protected.
- Chg: the texts of content are shown as plain text; readable names of content types; HumHub widgets, icons and confirmation dialogs; the script of the pages is an asset.
- Chg: console commands `simulate [--space=<guid>]`, `run`, `keep`, `status`.
- Chg: a change of the settings is logged at info level; the README lists the personal data the module stores.
- Chg: design, cases, tests and development environment are in `docs/DEVELOPER.md`.

1.0.0 (December 3, 2026)
------------------------
First version, submitted to the Marketplace and not published: old content
moved to a trash of the module, then handed to HumHub for deletion.
