# What happens when…

Every situation the module has to handle, what it does, and how sure we are.
Read this before enabling the deletion on a real platform.

> **Terms.** The pages of the module call the state 110 of the module the
> **trash** (tab *Trash*); this document uses its internal name,
> **quarantine**. "HumHub trash" here means the deleted state 100 of
> HumHub, which has no page and is purged at every daily run: the pages of the
> module call it "handed to HumHub for deletion".

**Verified by** says how each behaviour is known:

- a test name: covered by a test in `tests/codeception/` (a name alone is in
  `unit/RetentionServiceTest.php`; the others are `Class::method` in
  `unit/` or `functional/`), run with `bash tests/bin/run-humhub-tests.sh`
  on the official HumHub 1.19 image;
- *Core code*: read in the HumHub 1.19 source, not covered by a test;
- *Module code*: follows from the code of the module, not covered by a test;
- *Limit*: a known gap, see the last column.

Content states used below: 1 published, 10 draft, 20 scheduled, 100 deleted
(HumHub trash), **110 quarantine** (this module).

## 1. Selection by age

| Case | What happens | Verified by |
|---|---|---|
| Content newer than the age limit | Not selected. | `testRecentPostIsNotSelected` |
| Old content with a recent comment (age from the last activity) | Not selected: a comment refreshes `stream_sort_date`, and recent comments are checked too. | `testRecentCommentKeepsOldPost` |
| Old content with a recent like | Not selected: likes are content addons, and saving any addon refreshes `stream_sort_date` (`ContentAddonActiveRecord::afterSave`). | Core code |
| Old content with recent comments, age from the creation | Selected: with this setting only `created_at` counts. The comments are checked again before the deletion only if written after the quarantine began (section 3). | `CandidateFinderTest::testRecentCommentCountsOnlyForTheLastActivity` |
| Old content, simulation mode | Not moved. The preview and `content-retention/simulate` list it with the outcome of the checks. | `testSimulationChangesNothing` |
| Pinned content | Never selected. | `testPinnedPostIsKept` |
| Archived content | Never selected while *Keep archived content* is on (default). | `CandidateFinderTest::testArchivedContentIsKeptUnlessAllowed`, `VetoCheckerTest::testArchivedUnlessAllowed` |
| Draft, scheduled or deleted content | Never selected: only published content (state 1) is considered. | `CandidateFinderTest::testOnlyPublishedContentIsSelected` |
| Content type not ticked | Never selected. | `CandidateFinderTest::testOnlySelectedContentTypes`, `VetoCheckerTest::testTypeNotSelected` |
| Structural types (cfiles folders, galleries, custom pages, wiki pages) | Never selectable, also if written in the settings by hand: they hold other content. | `CandidateFinderTest::testStructuralTypesCannotBeSelected`, `VetoCheckerTest::testStructuralType`, `ConfigureFormTest::testStructuralTypesCannotBeChosen` |
| Global content (no space, no profile) | Never selected. | `VetoCheckerTest::testGlobalContent` (the selection joins the container) |
| Space not in scope, or in *Spaces never touched* | Never selected. | `CandidateFinderTest::testSelectedSpacesOnly`, `CandidateFinderTest::testExcludedSpaceIsNeverSelected` |
| Profile content, *Also content of user profiles* off (default) | Never selected. | `CandidateFinderTest::testProfileContentOnlyWhenIncluded` |
| Content with a report (Report Content module), open or closed | Kept: the moderators may still need it, and deleting the content would delete the report (foreign key). | `VetoCheckerTest::testReportedOpenOrClosed` (with a minimal `report_content` table) |
| Content with a protected topic | Kept. | `VetoCheckerTest::testProtectedTopic` |
| Content whose record cannot be loaded (its module is disabled, damaged data) | Kept: HumHub could not delete it properly. | `VetoCheckerTest::testRecordNotFound` |
| A check fails with an error (database error, unexpected data) | Not moved, error in the HumHub log, counted in *Check errors*. Remembered too, with a short growing wait (1, 2, 4… days, at most `Module::$recheckDays`): a fixed block of content whose checks keep failing cannot hide the content behind it run after run. | `VetoCheckerTest::testCheckTurnsAnErrorIntoAReasonToKeep`, `testCheckErrorsAreRememberedWithAGrowingWait` |
| Content kept by a check | Remembered in `content_retention_check` with the reason and skipped by the selection for about a month (30 days, plus up to a quarter more so that it does not all come back on the same day), then checked again. Saving the settings checks again only the content kept for a reason that depends on a changed setting (content types, archived content, protected topics) and the content whose check failed; a reference, a pin or a report does not depend on the settings. Only reasons to keep content are remembered, never "may be deleted". | `testKeptContentIsSkippedUntilCheckedAgain`, `ConfigureFormTest::testSaveStoresTheSettingsAndChecksAgainWhatDependsOnThem`, `ConfigureFormTest::testSavingUnrelatedSettingsKeepsTheChecks` |
| Many old protected content before the others | Each run reaches new content: the protected ones leave the selection until they are due for a new check. Without this the selection, which starts from the oldest id, could stop for ever on the first protected content. | `testSelectionReachesContentBehindManyKeptOnes` |
| Someone deletes or changes the content between the selection and the quarantine | The content row is read again and locked (`SELECT … FOR UPDATE`) in the transaction of the quarantine: if it is no longer published, or already has an item in the quarantine, it is left alone. Otherwise a later restore could undo the deletion. | `testContentChangedBeforeQuarantineIsLeftAlone` |
| Content restored by an administrator | Never selected again by the age rule. | `testRestorePutsPostBack` |
| Content put back by a check at the end of the waiting period (status *kept*) | The reason is remembered like at selection time; checked again after about a month. | Module code |
| Content taken out of the HumHub trash or put back by someone outside the module | Status *restored*: never selected again, like a restore from the module page. | `testContentTakenOutOfTheTrashIsRestored`, `testContentPutBackOutsideTheModuleIsRestored` |
| More candidates than *Most content handled per daily run* | The rest waits for the next run. At most ten times that number of candidates are checked per run, so that many vetoed candidates cannot make a run endless. | Module code |

## 2. References: content linked from elsewhere

HumHub has no foreign key for links written in text: deleting a linked
content leaves a broken link. The module looks for them in the text columns
of `Module::$referenceColumns` (posts, comments, wiki revisions, Messenger
messages, custom pages) and in the cover of galleries.

| Case | What happens | Verified by |
|---|---|---|
| Another post links the page of the content (`/s/space/post/post/view?id=15`, or `index.php?r=post%2Fpost%2Fview&id=15…` without pretty URLs) | Kept. This is the link users copy from the browser: `Content::getUrl()` returns it, not the permalink. | `testPostLinkedByPageUrlIsKept` |
| Another post links the permalink (`/content/perma?id=5` or `…content%2Fperma&id=5`) | Kept. | `testPostLinkedByPermalinkIsKept` |
| A comment of the content itself links the content | Does not count: own comments and the record itself are excluded. | `testOwnCommentsDoNotCountAsReferences` |
| Another record links a file of the content or of its comments (`file-guid:` rich text link, download URL with the GUID) | Kept. | Module code |
| A file of the content is the cover of a gallery | Kept. | `VetoCheckerTest::testUsedAsGalleryCover` (with a minimal `gallery_gallery` table) |
| A link to `perma?id=12` and a content with id 123 | Kept: the search matches text, so a longer id also matches. A false match only keeps content, it never deletes it. | Module code (by design) |
| Link in a column the module does not search (another module's own table), in an uploaded document, in an e-mail or outside HumHub | **Not found**: the content can be deleted and the link breaks. Add the column to `Module::$referenceColumns` if needed. | Limit |

## 3. The quarantine

| Case | What happens | Verified by |
|---|---|---|
| Content moved to the quarantine | State 110, one row in `content_retention_item` with the previous state, dates, number and size of the files. | `testOldPostIsMovedToQuarantine` |
| The daily purge of HumHub | Leaves it alone: `PurgeDeletedContents` only takes state 100. | `testTrashKeepsDeletedPost` |
| Streams and search | Hidden: they only return published content; the search index entry is removed when the state is no longer published (`ContentSearchService::update`). | Core code |
| Author or space administrator opens the permalink | Can still see it, as with any unpublished content (`Content::canView` falls back to `canEdit`). Other users cannot. | Core code |
| Someone tries to comment it | HumHub refuses comments on unpublished content. | Seen while writing the tests (`Could not save ContentAddonActiveRecord for unpublished state`) |
| A comment is written anyway (import, another module, SQL) | At the end of the waiting period the content goes back to its previous state (status *kept*). | `testNewCommentInQuarantinePutsPostBack` |
| Notifications about the content | Age rule: left as they are; HumHub deletes old notifications itself (2–3 months). Trash: already deleted by HumHub when the user deleted the content. | Core code |
| Moving to and from the quarantine | The dates and the editor that `Content::save()` refreshes on every save (`stream_sort_date`, `updated_at`, `updated_by`) are put back: a restored post does not jump to the top of the stream and is not shown as edited. | `testRestorePutsPostBack` |
| Administrator restores it | Back to its previous state; the age rule leaves it alone from then on. | `testRestorePutsPostBack` |
| Administrator restores content that an editor deleted in the meantime (no trash period for deleted content) | Refused: the content row is read again with a lock; it stays deleted, the entry is closed as *Handed back to HumHub* ("Deleted in the meantime") and the page says why. A restore never brings back content somebody deleted on purpose. | `testRestoreDoesNotBringBackContentDeletedInTheMeantime` |
| Restore of content whose space was deleted | Refused: without its space the content would be visible to every user (`Content::canView` returns true for content without a container). | Module code |
| An editor deletes content that is in the quarantine | With a trash period: it goes back to the quarantine as content deleted by a user (reason *trash*), for at least the trash period: it is not checked again, so a reference made meanwhile does not make it visible again. Without (0): it stays in the HumHub trash and is purged at the next daily run; the row of the module becomes *gone* (*released* if the module runs before the purge). | `testOldContentDeletedInTheTrashBecomesDeletedContent` |
| *Move to the trash only* mode | Content of the age rule stays in the quarantine until the mode changes or an administrator restores it. **It is never handed to the HumHub trash, so never deleted.** There is no "delete now" button yet. | `testQuarantineOnlyModeNeverDeletes` |

## 4. Deletion

The module never deletes content itself: when the waiting period is over it
hands the content to the HumHub trash, and HumHub deletes it at its next daily
run (see [DESIGN.md](DESIGN.md#decision-humhub-performs-the-final-deletion)).

| Case | What happens | Verified by |
|---|---|---|
| Waiting period over, "delete" mode | The checks run again; then the content goes to state 100 (status *trashed*, "Handed to HumHub for deletion") with its dates and editor kept. Comments, likes and files are still there. | `testPurgeDeletesPostWithCommentsAndLikesThroughHumHub` |
| At the next daily run | `PurgeDeletedContents` of HumHub calls `hardDelete()`. The next daily run of the module sees that the content row is gone (the foreign key set `content_id` to NULL) and records status *purged* ("Deleted by HumHub"). | `testPurgeDeletesPostWithCommentsAndLikesThroughHumHub` |
| Someone takes the content out of the HumHub trash before the next daily run | Status *restored* ("Taken out of the HumHub trash"): a wanted restore, the age rule leaves it alone from then on. | `testContentTakenOutOfTheTrashIsRestored` |
| The foreign key that sets `content_id` to NULL is missing | The deletion is still confirmed: the module looks for the content row itself. | `testDeletionIsConfirmedWithoutTheForeignKey` |
| HumHub does not delete content handed to its trash (its cron jobs stopped) | It stays *In the HumHub trash*; after two days the module page shows a warning. | `testStatisticsWarnAboutStoppedJobs` |
| Comments and their replies | Deleted by the comment module of HumHub. | `testPurgeDeletesPostWithCommentsAndLikesThroughHumHub` |
| Likes | Deleted by the like module of HumHub. | `testPurgeDeletesPostWithCommentsAndLikesThroughHumHub` |
| Files of the content and of its comments | Deleted from the database **and from the storage** (original and variants of each file, `file_history` rows), by the file module of HumHub on the deletion of each record. | `testPurgeDeletesFilesOfPostAndCommentsFromDatabaseAndStorage` |
| Activities, notifications, mentions, follows, topic/tag relations, reports, search index, record map | Deleted by the core handlers and foreign keys. | Core code |
| The deletion of a file fails half way | HumHub deletes the stored file **before** the database row, outside a transaction: the row can stay without its file. Same behaviour as the HumHub trash; the module cannot avoid it. | Core code (limit) |
| A check fails at the end of the waiting period (new comment, new report, new reference, now pinned…) | Back to its previous state, status *kept*, with the reason. | `testNewCommentInQuarantinePutsPostBack` |
| The content was deleted in the meantime by HumHub or another module | Status *gone*. | Module code |
| Someone deleted it in the meantime | The module lets go of it (status *released*); HumHub handles it. | Module code |
| Someone put it back (published, draft) in the meantime | Status *restored*: a wanted restore. | `testContentPutBackOutsideTheModuleIsRestored` |
| A check fails with an error at the end of the waiting period | **Not published again**: status *failed*, the content stays hidden in the quarantine and is tried again later (see "waits longer" below). Only a real reason puts content back. | `testCheckErrorAtHandOverKeepsQuarantine` |
| The record of content of the age rule cannot be loaded at the end of the waiting period | Same: status *failed*, stays hidden in the quarantine (it could not be checked again). | `testUnloadableRecordOfAgeRuleStaysInQuarantine` |
| Content not handed over for 3 runs or more | Warning on the module page; the number of attempts is shown in the Trash tab. | `testStatisticsWarnAboutStoppedJobs` |
| Content that keeps failing | It is never given up (that would leave it hidden for good without anybody knowing), but it waits longer: the next attempt is 1, 2, 4, 8, 16, then every 30 days (`Module::$maxRetryDays`), shown as the date it leaves the trash in the Trash tab. The oldest due content is handled first, so without this many failing items would take every place of each run and the content that is due would never be handed over. | `testFailedContentWaitsLongerAndDoesNotBlockTheOthers` |
| The record of trash content cannot be loaded at the end of its period (its module was disabled) | **Not handed to HumHub**: status *failed*, the content **stays hidden** in state 110 and is retried with a growing wait. In the HumHub trash `PurgeDeletedContents` would delete only the content row (`hardDeleteInternal()`) and leave the record and its files orphaned. Enable the module again or restore it. | `testUnloadableRecordStaysInQuarantine` |
| The change of state fails | Status *failed* ("Not handed to HumHub"), error in the HumHub log; retried with a growing wait. | Module code |
| Two runs at the same time (cron and console) | The second one does nothing (mutex). | Module code |

## 5. Trash with a waiting period

| Case | What happens | Verified by |
|---|---|---|
| *Content deleted by users stays in the trash* = 0 (default) | HumHub behaviour: deleted content is purged at the next daily run. | Module code |
| Days above 0: a user deletes a content | Moved from state 100 to the quarantine, with the user who deleted it; The daily purge of HumHub leaves it alone. | `testTrashKeepsDeletedPost` |
| Trash period over | Handed back to the HumHub trash in **every** mode, simulation included, and without the checks of the age rule: the user asked for the deletion. HumHub deletes it at the next daily run. | `testTrashKeepsDeletedPost` |
| Administrator restores a deleted content | Published again if it had been published, otherwise back to draft. | Module code |
| A space is deleted | HumHub soft-deletes its content. With a trash period the module first moves it to the quarantine, then, once the space is deleted, hands it back to the HumHub trash; content of the space already in the quarantine is handed back too. Either way it is purged at the next daily run and can never be restored without its space. | `testDeletedSpaceHandsContentBackToHumHub` (the hand-back; the event chain is core code) |
| A user is deleted | HumHub deletes the profile content immediately (no trash); the rows of the module lose their content and become *gone*. | Core code |

## 6. Life of the module

| Case | What happens | Verified by |
|---|---|---|
| The module is disabled | First every content of the quarantine is put back: age rule → previous state, trash → HumHub trash (purged at the next daily run). If any cannot be put back, the module **stays enabled** with an error. Then the uninstall migration drops the table. | `testDisablingPutsQuarantineBackToHumHub` |
| Content still in state 110 when the uninstall migration runs | Last safety net, before the table is dropped: age rule → previous state, trash → state 100, state 110 unknown to the table → **draft** (kept, only the author sees it; never deleted or shown to everybody). The update is a direct SQL update (the module classes may be gone), so the search index is not updated: rebuild it with `php yii search/rebuild` when content was put back this way. | `UninstallMigrationTest` |
| The module folder is removed without disabling it, or the cron jobs stop | Content still waiting in the quarantine **stays hidden in state 110 and nobody deletes it**, since HumHub does not know this state. Content already handed to the HumHub trash is deleted by HumHub anyway. Recovery: put the module back and let it run or disable it properly. | Limit |
| The cron jobs or the queue worker do not run | Nothing is moved or deleted; the trash keeps content beyond its period until they run again. When the last run is more than two days old, the module page shows a warning. | `testStatisticsWarnAboutStoppedJobs`, `testStatisticsAndWarningsAreShown` |
| The cron jobs never worked since the installation | No run is recorded: when the module was installed more than two days ago (date of its first migration in the `migration` table of HumHub), the module page shows a warning. | `testWarningWhenTheModuleNeverRan` |
| The cron job runs in one language, the administrator reads the page in another | Reasons and notes are stored in English and translated when shown (quarantine, log, statistics, preview); an unknown text is shown as it is. | `testReasonsAreShownInTheLanguageOfTheReader` |
| The content row disappears while its entry is still open | The entry is closed as *gone* and its `content_id` is emptied, whether the next run or the hand-over notices it. | `testGoneContentLeavesNoContentId` |
| A content with thousands of comments | The files of its comments are read with a subquery, not with a list of comment ids built in PHP. The reference search reads each text column once whatever the number of files. | `VetoCheckerTest::testFilesOfTheContentAndOfItsComments` |
| The page URL has another parameter ending in `id` (`pid=15&id=15`), or a longer id (`id=150`) | The pattern takes the parameter `id` itself (`?id=` or `&id=` followed by `&` or the end). The permalink patterns stay in any case. | `VetoCheckerTest::testPageUrlPatternTakesTheIdParameter` |
| A run is slow (large platform, many reference columns) | The duration of every run is shown in the Statistics tab; a run longer than 30 minutes (`Module::$slowRunMinutes`) is shown as a warning. | `testWarningWhenARunIsSlow` |
| A run fails with an error | Recorded in the history of the runs; the module page shows a warning until a run succeeds. | `testStatisticsWarnAboutStoppedJobs` |
| Settings are changed | Apply from the next run; content already in the quarantine keeps its deletion date. Every change is written to the HumHub log (warning level, with the id of the administrator and the new values), so it stays traceable. | `ConfigureFormTest::testSaveStoresTheSettingsAndChecksEverythingAgain` |

## 7. What the deletion does not reach

| Case | What happens |
|---|---|
| Backups | Deleted content and files stay in the backups for as long as they are kept. |
| Database size | InnoDB does not give the space back by itself: `OPTIMIZE TABLE` in a maintenance window (see [DESIGN.md](DESIGN.md#space-reclaimed)). |
| E-mails already sent (notifications, summaries), push notifications, copies downloaded by users | Outside HumHub: not reachable. |
| Messenger conversations, old file versions on their own, old activities, deactivated accounts | Not handled by this version. |

## 8. Facts about HumHub 1.19 found while building the module

| Fact | Consequence for the module |
|---|---|
| `content.state` is a signed `TINYINT`: MySQL silently stores 127 for larger values. | The quarantine state is 110. A first version used 150, which became 127, a state nobody handles: the content would have stayed hidden for ever. Found by the tests. |
| `PurgeDeletedContents` deletes every content in state 100 at each daily run, with no waiting period. | Hence the quarantine state and the trash feature; at the end of the waiting period the module relies on it for the final deletion. |
| When the record of a content in state 100 cannot be loaded, `PurgeDeletedContents` calls `Content::hardDeleteInternal()`, which deletes only the content row. | Such content is never handed to the HumHub trash. |
| `Content::save()` refreshes `stream_sort_date` on every save, `updated_at`/`updated_by` too, and `updated_at ≠ created_at` shows the content as edited. | The module puts these three attributes back after each change of state. |
| Saving a comment or a like refreshes `stream_sort_date` of the content. | Likes count as activity. Tests that backdate content must do it after adding comments or likes. |
| `Content::getUrl()` returns the page of the record, not the permalink. | Both forms are searched as references. |
| `Like` has `content_id` and no `object_model` any more. | — (tests) |
| HumHub refuses comments on unpublished content. | Content in the quarantine cannot be commented through HumHub. |
| `Content::canView()` returns true for content without a container. | Content of a deleted space is never restored. |
| `File::beforeDelete()` deletes the stored file before the database row, outside a transaction. | Documented limit (section 4). |
