# Developer documentation

For developers, and for operators who want to know in detail how the module
works before they enable the deletion.

- *Running the tests*
- *Development environment and screenshots*
- *Design*: how HumHub deletes content and why the module works this way
- *What happens when…*: every situation, and how it is verified

The scripts in `tests/bin` and `tests/docker-compose.yml` are in the
[repository](https://github.com/Freyrr/humhub-modules-content-retention), not
in the package of the Marketplace.

## Running the tests

The tests need Docker. From the module root:

```
bash tests/bin/run-humhub-tests.sh            # unit and functional
bash tests/bin/run-humhub-tests.sh unit --keep  # keep the containers for faster reruns
DB_ENGINE=mysql bash tests/bin/run-humhub-tests.sh unit   # on MySQL 8.4
php tests/bin/check-translations.php          # every language translates every text
```

The script starts MariaDB 11 (MySQL 8.4 with `DB_ENGINE=mysql`) and the
official `humhub/humhub:1.19` image (which ships Codeception and the HumHub
test suite), installs the test database, enables the module and runs the
suites. The containers are `content-retention-test-*-ENGINE`; containers left
by an earlier run are reused only when they run the HumHub asked for, mount
this folder and have a complete install, and are recreated otherwise. It also creates minimal tables of
modules that are not part of the core (`report_content`, `gallery_gallery`,
`message_entry`, `custom_pages_template_element_content`), with only the
columns the checks read, so that those checks are tested too. The names of
those tables and columns come from the source of the modules; they were not
verified on an installation with Mail, Gallery, Custom Pages and Report
Content: a renamed table is skipped by the checks (`VetoCheckerTest::testMissingReferenceTablesAreSkipped`),
so a reference there would not be found.

`unit/HumHubContractTest` and the script of the next section are the ones to
run first on a new version of HumHub.

The unit tests enable the module in space 2 of the HumHub fixtures, in the
mode that lists.

| Test class | What it covers |
|---|---|
| `unit/RetentionServiceTest` | The lifecycle: listing, notification, keeping, deletion the normal way, purge by HumHub, runs and statistics |
| `unit/CandidateFinderTest` | The selection: space, age, activity, limits, flags, states, content already handled |
| `unit/VetoCheckerTest` | Each check that keeps content |
| `unit/ContentLabelTest` | Who can read the text of a content, plain text, type names |
| `unit/ConsoleCommandsTest` | The console commands |
| `unit/ConfigureFormTest` | The global settings and the settings of a space within the limits |
| `unit/DailyRunTest` | The date of the next daily run |
| `unit/HumHubContractTest` | What the module takes for granted in HumHub: tables, columns and their types, classes and methods, the form of the links; the whole life of a content with every form of the rule, without any error, also hidden in the log |
| `functional/AdminAccessCest` | Access to the administration and to the page of the space, keeping content, settings of a space |
| `functional/CoreEventsCest` | The web event of `config.php` through a real request: the entry *Due for deletion* in the menu of a space. The daily run of the cron, triggered by a real `CronController`, is in `HumHubContractTest` |

## New versions of HumHub and updates of the module

Before a release, the matrix runs everything:

```
bash tests/bin/run-humhub-matrix.sh
HUMHUB_VERSIONS="1.19.6 1.20.0" bash tests/bin/run-humhub-matrix.sh
DB_ENGINES=mariadb SKIP_UPGRADE=1 bash tests/bin/run-humhub-matrix.sh
```

The unit and functional suites on every version of HumHub in
`HUMHUB_VERSIONS` (default 1.19.0, the oldest `module.json` accepts; 1.19.5;
1.19.6, the latest) on MariaDB 11 and MySQL 8.4, then `test-upgrade.sh` on
the latest version and both engines: from the version published on the
Marketplace (asked to it at the start; `FROM_MODULE` overrides it) and from
the latest tag, and from the published version with HumHub updated from the
oldest version of the list. A summary at the end, the logs in
`tests/docker/matrix/`. When a new HumHub comes out, add it to
`HUMHUB_VERSIONS`.

```
# The tests on another version of HumHub (any tag of the Docker image)
HUMHUB_IMAGE=humhub/humhub:1.20.0 bash tests/bin/run-humhub-tests.sh
# Only what the module takes for granted in HumHub: about a minute
HUMHUB_IMAGE=humhub/humhub:1.20.0 CR_TEST_FILE=HumHubContractTest bash tests/bin/run-humhub-tests.sh unit

# The update from every released version to the code of this folder
bash tests/bin/test-upgrade.sh
# From one version, and HumHub updated together with the module
HUMHUB_IMAGE_BEFORE=humhub/humhub:1.19.0 HUMHUB_IMAGE=humhub/humhub:1.20.0 bash tests/bin/test-upgrade.sh v1.1.2
# On MySQL 8.4
DB_ENGINE=mysql bash tests/bin/test-upgrade.sh v1.1.1
```

A check that cannot read a renamed table is skipped or keeps every content,
without an error for the user: `HumHubContractTest` fails instead, and says
which column or method changed. **When a query of the module reads a new
column, or the module calls a new method of HumHub, add it to its lists.**

`test-upgrade.sh` installs each released version (the git tags) on a real
HumHub, fills it with its demo data and replaces the code with the one of
this folder. It checks that settings, list, dates, decisions, log and history
are the same after the update, that the update and the notifications left
in the queue wrote no error and no warning in the log of HumHub (the table
`log`; the start and the end of a rebuild of the search index, which the core
writes as warnings, are left out; mail goes to files), that the notifications
are sent and shown, that the unit and functional suites of this folder pass
on the updated database (`SUITES=0` leaves them out), that the next run deletes only the content whose notice
period is over, that uninstalling removes the tables, and that the tables
after the update are those of a new installation. The last one fails when
`m261215_000000_initial` is changed instead of adding a migration. The
containers are `content-retention-upgrade-ENGINE-VERSION-*`.

`.github/workflows/humhub.yml` runs all of this on GitHub: on every push with
HumHub 1.19.0 and the current stable version, and every Monday also with the
nightly builds of the next ones. A failure with `experimental-nightly` (the
next minor version, still in development) does not fail the workflow: read
its jobs. The workflow can also be started by hand for one version.

**HumHub 1.20** (in development, build of December 23, 2026): its
notifications are rewritten and the module does not work there yet. The table
`notification` has no `source_class` and `source_pk`, and `BaseNotification`
no `about()`, `sendBulk()`, `getViewParams()` and `html()`. `category()` is
static there, so PHP stops with a fatal error as soon as `ContentDue` is
loaded, for example by the queue.

## Development environment and screenshots

`tests/docker-compose.yml` runs a HumHub at http://localhost:8081 with the
module mounted read-only. From the module root:

```
bash tests/bin/dev-setup.sh           # install HumHub, enable the module, add demo data
bash tests/bin/dev-setup.sh --reset   # start over from empty volumes
python tests/bin/take-screenshots.py  # needs Chrome and selenium
```

The demo data (`tests/bin/DemoDataController.php`, registered only in that
container) creates spaces that use the module, users and posts of the last
three years, runs the module for real and adds a history of daily runs for
the statistics. The administrator account is in `dev-setup.sh` (local
development data only).

The screenshots in English go to `resources/screenshots` and are listed in
`module.json` (the Marketplace shows them); the same screenshots in Italian
go to `resources/screenshots/it`, which is not shipped.

`python tests/bin/build-marketplace-zip.py` builds `content-retention.zip`
for the HumHub Marketplace, without the development tools.

## Design

### How HumHub deletes content (1.19)

- Deleting a content from the user interface is a **soft delete**
  (`ContentActiveRecord::softDelete()`): the `content.state` column becomes
  `Content::STATE_DELETED` (100), the notifications about the content are
  deleted, and the content leaves streams and search.
- The daily cron job queues `PurgeDeletedContents`, which calls
  `ContentActiveRecord::hardDelete()` on every content in state 100. A
  recycle bin module may keep it longer.
- `hardDelete()` deletes the record; event handlers of the core then delete
  what belongs to it: comments (with their replies and files), likes, files
  (database row, stored file, variants, `file_history`), activities,
  notifications, mentions, follows, tag relations (foreign key), reports of the
  reportcontent module (foreign key), the search index entry and the record map.
- Files are deleted record by record: the file module listens to the
  deletion of any record and deletes the files attached to it. Deleting the
  post deletes its files; deleting each comment deletes the files of the
  comment. Verified on the storage by
  `testFilesOfPostAndCommentsAreDeletedWithIt`.
- `File::beforeDelete()` deletes the stored file before the database row,
  outside of any transaction: a failed deletion can leave the row without its
  file. The module does not make this worse, but cannot avoid it either.
- Some references have no foreign key and are not cleaned by HumHub: links to
  a content or a file written in the text of other posts, comments or
  messages (`file-guid:` links, permalinks), the cover image of a gallery
  (`thumb_file_id`). Deleting the target leaves a broken link.
- `ContentActiveRecord::afterSave()` saves the content too, which refreshes
  `stream_sort_date` and `updated_at`: saving a record (an edit, a new
  version of a file) makes the content new again. Saving a comment refreshes
  `stream_sort_date` of its content; likes do not.

### Strategies considered

| Strategy | Verdict |
|---|---|
| **A. Notice period, then the normal deletion** (chosen, 1.1.0). Old content is listed in a table of the module and stays visible; the space administrators are notified and can keep it; at the end of the notice period it is checked again and soft-deleted like a user would. | Uses only public HumHub APIs, changes no content until the deletion, and the deletion is exactly the one of HumHub, recycle bin included. Agreed with the reviewers of the Marketplace. |
| B. A content state of the module (a "quarantine" hiding the content), handed to HumHub later. | The design of 1.0.0, never published. Hidden content is a state HumHub does not know: if the module is removed, the content stays hidden. A recycle bin module will cover recovery. |
| C. Delay the core purge by intercepting `PurgeDeletedContents`. | Changes a core job for every content and depends on the queue internals. |
| D. Copy rows to archive tables, then delete them. | Rejected: every module has its own tables and relations. |
| E. SQL deletes in batches. | Rejected: leaves orphan comments, likes, files, activities and notifications. |

### Lifecycle

1. **Spaces.** The module is a `ContentContainerModule` for spaces. A space
   takes part when the module is enabled in it (or *Always activated*) and the
   space is active. `Module::getRule()` gives the rule of a space: its
   settings, or the global defaults, clamped to the global limits.
2. **Selection** (daily run, `CandidateFinder`). An SQL query keeps the
   published content of the space, of the chosen types, not pinned, not
   archived (optional), older than the age of the space. With the age counted
   from the last activity, `updated_at`, `stream_sort_date`, recent comments
   and recent likes must all be older too. Content with an open item, kept
   by the space, deleted by the module or restored after it is left out.
3. **Checks** (`VetoChecker`) on each candidate: structural type, report,
   protected topic, reference from the text of another record or a gallery
   cover, record that cannot be loaded. A check that fails with an error
   keeps the content. A reason to keep the content is remembered in
   `content_retention_check` and the selection skips it until it is due for a
   new check (30 days plus up to a quarter more, `Module::$recheckDays`); an
   error is remembered with a wait of 1, 2, 4… days. Saving the settings
   forgets the reasons that depend on a changed setting and the errors.
4. **Listing.** An item with status `due` and `delete_after` = now + the
   notice period of the space. The content is not changed.
5. **Notification.** After each run the administrators of each space with
   newly listed content get one `ContentDue` notification, at most once in
   `Module::$noticeIntervalDays` (web and e-mail,
   category *Content due for deletion*), with the number of content and, in
   the mode that deletes, the first date, read from the list when it is
   shown. It replaces the earlier notification of the space, which would
   only repeat the same list. Items are marked `notified_at`
   only when the notification was sent: if it fails, the next run tries
   again, and the notification that comes late gives the whole notice
   period from then. Content the administrators were not told about is
   never deleted. What is listed between two notifications waits for the
   next one: its date already counts from there. `DeletionSoon` reminds them
   `Module::$reminderDays` before a deletion; one reminder also stands for
   the deletions of the following week. When they were last told and
   reminded is in the settings of the space (`toldAt`, `remindedUntil`);
   both are forgotten when the mode changes to the one that deletes and when
   the space has no administrator.
6. **Keeping.** A space administrator keeps an item (`saved`, with their
   id): the content is never listed again. *Allow again* turns it into
   `released`, and the rule may list it again with a new notice period.
7. **Deletion** (mode *List and delete* only), when `delete_after` is past:
   the content must still be published, in the same space, still match the
   rule of the space, have no activity since it was listed and pass every
   check. Then, in a transaction that locks the content row and reads the
   item again (a keep during the checks wins), the module calls
   `softDelete()` on the record: status `handed`.
8. **Purge by HumHub** at its daily run. The next run of the module sees
   that the content row is gone and records `purged`; if the content was
   taken back (recycle bin, administrator) it records `restored`, and the
   rule leaves it alone from then on.

When the mode changes to *List and delete*, every listed item gets a full
notice period from that day and is notified again (`restartNotice()`): the
administrators may have ignored a list that deleted nothing.

#### Safety nets

- Disabling the module in a space releases its open items
  (`disableContentContainer()`); a run also releases the items of spaces that
  no longer take part (module disabled, space archived or deleted).
- A content that cannot be deleted (record not loadable, error) stays listed
  with status `failed` and is tried again after 1, 2, 4… days, at most 30
  apart (`Module::$maxRetryDays`), so that it never takes the places of the
  content that is due. After three attempts the administration page warns.
- A mutex prevents two runs at the same time; each run handles at most
  *Most content handled per space and daily run* items per space for the
  listing and for the deletion, and checks at most `Module::$maxChecksPerRun`
  content (5000) in all the spaces together. When that is reached, the next
  run starts from the space after the one where this run stopped
  (`resumeAfterSpace`), so that on a platform with hundreds of spaces the
  first runs after the activation stay short and every space gets its turn.
- A run stops after `Module::$maxRunMinutes` (45): the queue of HumHub ends a
  job after an hour. Once a minute it records the space it is working on
  (`resumeAfterSpace`), so that a run that is killed all the same does not
  make the next one start again from the same spaces. A run without an end
  is shown as a warning.
- An error in one space is logged and recorded in the run (*N space(s)
  failed*, shown as a warning); the other spaces are handled anyway.
- The log keeps the type, id, space, dates, outcome and size of the files,
  never the text of the content.
- Every run is recorded in `content_retention_run` with its counters, the
  reasons content was kept and the error, if any. The administration page
  shows a warning when the last run is more than two days old, failed or took
  more than 30 minutes, when the module never ran two days after its
  installation, and when content could not be deleted for three runs.

#### Tables

| Table | Content |
|---|---|
| `content_retention_item` | One row per listed content: open while `due`/`failed`, then the log. Foreign key on `content` with SET NULL, so the log survives the content; `updated_by` is the space administrator who kept the content (SET NULL). |
| `content_retention_check` | Content kept by a check, with the reason and the date of the next check. Foreign key on `content` with CASCADE. |
| `content_retention_run` | One row per run, kept `Module::$runHistoryDays` (730 by default) for the statistics. |

The module uses no SQL function of a specific database: queries go through
the query builder of Yii, and the totals per month are grouped in PHP. Only
the tests use `SET FOREIGN_KEY_CHECKS` (MySQL/MariaDB).

### Space reclaimed

Files are removed from the storage when HumHub purges the content. The
database does not give space back to the file system by itself (InnoDB): run
`OPTIMIZE TABLE` on the large tables (`content`, `comment`, `file`,
`activity`, `notification`) in a maintenance window if needed. Deleted data
stays in the backups for as long as the backups are kept.

### Not covered

User profiles, messenger conversations (not content), old file versions
(`file_history`), old activities and deactivated accounts.

## What happens when…

**Verified by** says how each behaviour is known:

- a test name: covered by a test in `tests/codeception/` (a name alone is in
  `unit/RetentionServiceTest.php`; the others are `Class::method`), run with
  `bash tests/bin/run-humhub-tests.sh` on the official HumHub 1.19 image;
- *Core code*: read in the HumHub 1.19 source, not covered by a test;
- *Module code*: follows from the code of the module;
- *Limit*: a known gap.

### 1. Spaces and settings

| Case | What happens | Verified by |
|---|---|---|
| Space that did not enable the module | Left alone. | `testSpacesThatDidNotEnableTheModuleAreLeftAlone`, `CandidateFinderTest::testOnlyTheSpacesThatEnabledTheModule` |
| *Always activated* for spaces | Every active space takes part; the spaces cannot turn it off. | Core code (`getDefaultState`), `Module::getEnabledSpaces()` |
| Archived space | Takes no part; its open items are released by the next run. | `CandidateFinderTest::testArchivedSpaceTakesNoPart`, `testListOfASpaceThatNoLongerTakesPartIsReleasedByTheRun` |
| Module disabled in a space | Its open items are released at once: nothing listed there is deleted. | `testDisablingTheModuleInTheSpaceReleasesItsList` |
| A space chooses an age or notice period beyond the limits | Refused by the form; values written by hand are clamped. | `ConfigureFormTest::testSpaceFormStaysWithinTheLimits`, `CandidateFinderTest::testTheSpaceCannotGoBeyondTheLimits`, `AdminAccessCest::testSpaceSettingsStayWithinTheLimits` |
| A space chooses a type the platform does not allow | Ignored. | `CandidateFinderTest::testContentTypesOfTheSpaceWithinTheAllowedOnes` |
| A space has no own values | It follows the global defaults, also when they change. | `ConfigureFormTest::testSpaceFormUsesTheGlobalValuesUntilChanged` |
| A space chooses to always use its values | All of them are stored and stay when the platform changes, within its limits. Also for the values stored by version 1.1.3 or earlier. | `ConfigureFormTest::testSpaceCanAlwaysUseItsValues`, `testValuesStoredByAnEarlierVersionStay` |
| A space changes only one value | It still follows the global defaults for the others. | `ConfigureFormTest::testSpaceStoresOnlyWhatDiffersFromThePlatform` |
| Global defaults outside the limits | Refused by the form. | `ConfigureFormTest::testTheDefaultsMustBeWithinTheLimits` |
| Settings are changed | Apply from the next run; listed content keeps its date. Every change is logged at info level (category `content-retention`, with the id of the administrator and the new values). | `ConfigureFormTest::testSaveStoresTheSettingsAndChecksAgainWhatDependsOnThem` |

### 2. Selection and listing

| Case | What happens | Verified by |
|---|---|---|
| Content newer than the age of the space | Not listed. | `testRecentPostIsNotListed`, `CandidateFinderTest::testRetentionDaysOfTheSpace` |
| Old content with a recent edit, comment or like (age from the last activity) | Not listed. | `CandidateFinderTest::testRecentEditCountsOnlyForTheLastActivity`, `testRecentCommentCountsOnlyForTheLastActivity`, `testRecentLikeCountsForTheLastActivity` |
| A new version of a file | Saving the record refreshes the dates of the content: it is new again. | `CandidateFinderTest::testNewFileVersionCountsAsActivity` (saving the record, as a new version does) |
| Age from the creation | Only `created_at` counts. | `CandidateFinderTest::testRecentEditCountsOnlyForTheLastActivity` |
| Old content listed | Status *due*, delete date = now + notice period of the space; the content is not changed. | `testOldPostIsListedAndStaysVisible`, `testTheNoticePeriodOfTheSpace` |
| Simulation mode | Nothing is listed. The preview and `content-retention/simulate` show what would be. | `testSimulationChangesNothing`, `ConsoleCommandsTest::testSimulateListsCandidatesAndChangesNothing` |
| Pinned, archived (option), draft, scheduled or deleted content | Never listed. | `CandidateFinderTest::testPinnedContentIsNeverSelected`, `testArchivedContentIsKeptUnlessAllowed`, `testOnlyPublishedContentIsSelected` |
| Structural types (cfiles folders, galleries, custom pages, wiki pages) | Never selectable: they hold other content. An empty folder stays. | `CandidateFinderTest::testStructuralTypesCannotBeSelected`, `ConfigureFormTest::testStructuralTypesCannotBeChosen` |
| Content with a report, open or closed | Kept. | `VetoCheckerTest::testReportedOpenOrClosed` |
| Content with a protected topic | Kept. | `VetoCheckerTest::testProtectedTopic` |
| Content linked from elsewhere | Kept (section 3). | `testPostLinkedElsewhereIsNotListed` |
| Content whose record cannot be loaded | Kept. | `VetoCheckerTest::testRecordNotFound` |
| A check fails with an error | Not listed; remembered with a growing wait so that it cannot hide the content behind it. | `testCheckErrorsAreRememberedWithAGrowingWait`, `VetoCheckerTest::testCheckTurnsAnErrorIntoAReasonToKeep` |
| Content kept by a check | Skipped for about a month, then checked again. | `CandidateFinderTest::testContentKeptByACheckComesBackWhenDue`, `testCheckDatesAreSpread` |
| Content already listed, kept by the space, deleted by the module or restored after it | Not listed again. | `CandidateFinderTest::testContentHandledByTheModuleIsNotSelected`, `testKeptContentIsNeverListedAgain` |
| More candidates than the maximum per run | The rest waits for the next run; at most ten times that number are checked per run. | Module code |

### 3. References: content linked from elsewhere

HumHub has no foreign key for links written in text. The module looks for
them in the text columns of `Module::$referenceColumns` (posts, comments,
wiki revisions, messages of the Mail module, custom pages and their template
elements) and in the cover of galleries.

`ReferenceIndex` reads all those texts once per run and keeps the links in
memory: the ids of contents and comments, the route and id of pages, the GUIDs
of files. A search per content would read every text each time. Measured on
HumHub 1.19.6 with 262,144 comments, a fifth of them with links: 4 to 7
seconds and 10 MB once (about 100 bytes per linked target), then 2 to 4
milliseconds per content; the search with `LIKE` took more than 10 seconds
per content. Long texts are read a few at a time, for the 128 MB PHP has by
default.

Before each deletion the texts written since are read too. Those *edited*
since are searched at most every 10 seconds (`Module::$editedTextsSeconds`),
because there is no index on `updated_at` and the search reads the whole
table; a table without `updated_at` is read again as a whole up to 1000 rows.
Measured with 1,048,576 comments: 16 seconds and 41 MB for the first reading,
1.7 seconds for a search of the edited texts, about 8 milliseconds per
deletion on average with the interval of 10 seconds. A link added by an edit
in the seconds between two searches can be missed; 0 closes that gap, at the
price of a search per deletion.

Everything is read again after 15 minutes. What can also be missed is a link
added in the last 15 minutes by editing a text in place in a larger table without `updated_at`
(for example more than 1000 elements of custom pages).

| Case | What happens | Verified by |
|---|---|---|
| Another post links the page of the content or its permalink | Kept. | `testPostLinkedElsewhereIsNotListed`, `testReferenceMadeDuringTheNoticePeriodKeepsTheContent` |
| Another record links a comment of the content | Kept: its permalink, or the address with `contentId` that the browser shows after it. | `VetoCheckerTest::testReferencedByALinkToOneOfItsComments` |
| A comment of the content itself links it | Does not count. | `VetoCheckerTest` |
| Another record links a file of the content or of its comments | Kept. | `VetoCheckerTest::testReferencedByFileGuid`, `testReferencedByFileGuidOfOneOfItsComments` |
| A private message or a custom page made from a template links it | Kept (the JSON form `\/` is searched too). | `VetoCheckerTest::testReferencedInAPrivateMessage`, `testReferencedInACustomPageMadeFromATemplate`, `testPageUrlIsFoundInJson` |
| A file of the content is the cover of a gallery | Kept. | `VetoCheckerTest::testUsedAsGalleryCover` |
| A link to content 1599 and a content with id 15 | Not a reference: the whole id counts. | `VetoCheckerTest::testALinkToALongerIdIsNoReference` |
| A link written while the run goes on | Found before the deletion. | `VetoCheckerTest::testLinksWrittenDuringTheRunAreFoundBeforeTheDeletion` |
| A link added by editing an old text right before the deletion | Found, unless it was added in the last 10 seconds (see above). | `VetoCheckerTest::testLinksAddedByAnEditAreFoundBeforeTheDeletion` |
| Reading the texts fails once | Tried again; an error that stays keeps every content. | `VetoCheckerTest::testATransientErrorIsTriedAgain` |
| Link in a column the module does not search, in a document, an e-mail or outside HumHub | **Not found**: the link breaks. Add the column to `Module::$referenceColumns` if needed. | Limit |

### 4. Notice period

| Case | What happens | Verified by |
|---|---|---|
| Content listed | The space administrators get a notification at the next run, at most once a week (web and e-mail by default); it replaces the earlier one of the space. The authors are not notified. | `testSpaceAdministratorsAreNotifiedOnce`, `testAdministratorsAreToldOnceAWeek`, `testOneNotificationPerSpace`, `testNotificationTextAndLink` |
| The deletion is near | A reminder three days before, at most once a week, only in the mode that deletes. | `testReminderBeforeTheDeletion`, `testNoReminderWhenNothingIsDeleted` |
| The page *Due for deletion* | In the space menu, for its administrators only (system administrators included). Members get 403. | `AdminAccessCest::testSpaceAdministratorSeesTheListAndKeepsContent`, `testSpaceMembersAndOtherUsersCannotOpenThePage`, `testThePageNeedsTheModuleInTheSpace` |
| A space administrator keeps content | Status *kept by the space*, with their id; never listed again, never deleted. | `testKeptContentIsNeverListedAgain`, `AdminAccessCest::testSpaceAdministratorSeesTheListAndKeepsContent` |
| Several content are chosen and kept together | Only those of the list of that space. | `AdminAccessCest::testSelectedContentIsKeptTogether` |
| The administrator changes their mind | *Allow again*: the rule may list it again, with a new notice period. | `testKeepingCanBeWithdrawn` |
| Text of private content | Shown only to administrators who may see it in HumHub; the administration lists show no text at all. | `ContentLabelTest`, `AdminAccessCest::testPrivateContentIsNotReadableInThePreview`, `testSpacesTabShowsNoContent` |
| Mode *List only* | Nothing is ever deleted. | `testListModeNeverDeletes` |
| Switch to *List and delete* | Listed content gets a full notice period from that day and the administrators are notified again. | `testSwitchingToDeletionRestartsTheNoticePeriod` |
| The mode is changed outside the settings page | The next run sees that the last one was in another mode and restarts the notice period too. | `testModeChangedOutsideTheSettingsPageRestartsTheNoticePeriod` |
| Used, deleted, unpublished or moved while listed, in every mode but the simulation | Taken out of the list by the next run (`refreshList()`), counted as *no longer due*; deleted, unpublished and moved content is not shown any more at once (`RetentionItem::findListed()`). | `testTheListIsRefreshedByEveryRun`, `testUsedContentIsNotListedAgainAtOnce` |
| Kept content is moved to another space | The decision follows it at the next run. | `testKeptContentFollowsItsContentToAnotherSpace` |

### 5. Deletion

| Case | What happens | Verified by |
|---|---|---|
| Notice period over, mode *List and delete* | Checked again, then `softDelete()`, as when a user deletes it: status *deleted, not purged yet*. Comments, likes and files are still there. | `testDueContentIsDeletedTheNormalWayOfHumHub` |
| At the next daily run of HumHub | `PurgeDeletedContents` purges it with comments, likes and files (database and storage); the next run of the module records *deleted for good*. | `testDueContentIsDeletedTheNormalWayOfHumHub`, `testFilesOfPostAndCommentsAreDeletedWithIt` |
| A recycle bin module keeps deleted content | The item stays *deleted, not purged yet* until it is purged. | Module code |
| Content taken back after the deletion | Status *restored after the deletion*; the rule leaves it alone from then on. | `testContentTakenBackAfterTheDeletionIsLeftAlone` |
| Edited, commented or liked during the notice period | Kept. | `testActivityDuringTheNoticePeriodKeepsTheContent` |
| Linked, pinned, reported during the notice period, or the rule of the space changed | Kept, with the reason. | `testReferenceMadeDuringTheNoticePeriodKeepsTheContent`, `testContentThatNoLongerMatchesIsKept` |
| Deleted, made a draft or moved to another space in the meantime | Released, with the reason; nothing is changed. | `testContentDeletedOrChangedMeanwhileIsReleased` |
| Kept by an administrator while the checks run | The keep wins: the content row is locked and the item read again before the deletion. | `testKeepingWinsOverADeletionThatIsRunning` |
| Record that cannot be loaded | **Not deleted**: `PurgeDeletedContents` would delete only the content row and leave the record and its files orphaned. Status *deletion failed*, tried again later. | `testUnloadableRecordIsNotDeleted` |
| A check fails with an error | Not deleted, tried again later. | `testCheckErrorAtDeletionKeepsTheContent` |
| Content that keeps failing | Tried again after 1, 2, 4, 8, 16, then every 30 days; warning after three attempts. | `testFailedContentWaitsLonger` |
| The content row disappears while its item is open | The item is closed as *gone*, without `content_id`. | `testGoneContentLeavesNoContentId` |
| The mode is changed during a run | The run stops at the next content. | `testARunStopsWhenTheModeIsChanged` |
| Two runs at the same time | The second one does nothing (mutex). | Module code |
| Many spaces, much old content (first run after the activation) | At most `Module::$maxChecksPerRun` checks per run in all the spaces; the next run goes on from where this one stopped. | `testChecksOfARunAreLimitedForAllTheSpacesTogether` |
| A run takes too long | It stops after 45 minutes; the next one goes on from there. | `testARunStopsWhenItsTimeIsOver` |
| The last space is cut short | It comes first at the next run. | `testTheLastSpaceIsFirstWhenItWasCutShort` |
| A run is killed | The next one goes on after the space it was working on; the administration page warns. | `testAnInterruptedRunIsContinuedAndShown` |
| An unexpected error in one space | Logged and shown as a failed run; the other spaces are handled. | `testErrorInOneSpaceDoesNotStopTheOthers` |

### 6. Life of the module

| Case | What happens | Verified by |
|---|---|---|
| The module is disabled or uninstalled | Its tables are dropped. No content is ever in a state of the module, so nothing has to be put back. | Module code |
| The notification system fails | The content is not marked as notified and not deleted; the next run notifies again, with the whole notice period from then. | `testFailedNotificationIsSentAgainAndDelaysTheDeletion` |
| A space without active administrators (deleted or disabled) | Its list counts as not notified: nothing is deleted, and the administration page warns. An administrator who comes later is told and gets the whole notice period. | `testNothingIsDeletedInASpaceWithoutActiveAdministrators` |
| The notification system stays broken | Nothing is deleted and the list keeps growing; every failure is in the error log (category `content-retention`). | Module code |
| Several daily jobs left in a queue that was stuck | The first one runs; the others are skipped while the last daily run is less than 20 hours old (`Module::$minHoursBetweenRuns`). | `testQueuedJobsDoNotRepeatTheDailyRun` |
| *Always activated*, or a space that disabled the module | The spaces of a run are found with one query, with the same answer as HumHub for each space. | `testEnabledSpacesAreTheOnesOfHumHub` |
| The cron jobs or the queue worker do not run | Nothing is listed or deleted; after two days the administration page warns. | `testWarningWhenARunIsSlowOrFailed`, `AdminAccessCest::testStatisticsAndWarningsAreShown` |
| The cron jobs never worked since the installation | Warning two days after the first migration of the module. | `testWarningWhenTheModuleNeverRan` |
| A run is slow or fails | Shown in the statistics; warning above 30 minutes or on an error. | `testWarningWhenARunIsSlowOrFailed` |
| The cron job runs in one language, the administrator reads in another | Reasons and notes are stored in English and translated when shown. | `VetoCheckerTest::testReasonsAreShownInTheLanguageOfTheReader`, `testEveryStoredNoteIsTranslated` |
| Old log entries | Deleted after *Keep log entries for*; the decisions of the spaces (kept, restored) stay while their content exists. | `testOldLogEntriesAreDeletedButNotTheDecisionsOfTheSpaces` |

### 7. What the deletion does not reach

| Case | What happens |
|---|---|
| Backups | Deleted content and files stay in the backups for as long as they are kept. |
| Database size | InnoDB does not give the space back by itself: `OPTIMIZE TABLE` in a maintenance window. |
| E-mails already sent, push notifications, copies downloaded by users | Outside HumHub: not reachable. |
| User profiles, messenger conversations, old file versions on their own, old activities, deactivated accounts | Not handled by this version. |

### 8. Facts about HumHub 1.19 found while building the module

| Fact | Consequence for the module |
|---|---|
| `PurgeDeletedContents` deletes every content in state 100 at each daily run. | The notice period happens before the deletion; a recycle bin module may add a period after it. |
| When the record of a content in state 100 cannot be loaded, `PurgeDeletedContents` calls `Content::hardDeleteInternal()`, which deletes only the content row. | Such content is never deleted by the module. |
| `ContentActiveRecord::afterSave()` saves the content, which refreshes `stream_sort_date` and `updated_at`. | A new file version or an edit counts as activity. |
| Saving a comment refreshes `stream_sort_date`; a like does not. | Likes are searched in the `like` table. |
| `Content::getUrl()` returns the page of the record, not the permalink. | Both forms are searched as references. |
| `BaseNotification::sendBulk()` goes through the queue, and `SocialActivity::__serialize()` keeps only the source and the originator: the payload is lost. | `ContentDue` reads the number of content and the first deletion date from the list of the space when it is shown or mailed (`testNotificationTextAndLink`). |
| The `params` of `Sort` and `Pagination` replace the query parameters of their links and are where the current page and order are read from. | The lists of the space page pass the request parameters with `cguid` (`AdminAccessCest::testSpaceListsCanBePagedAndSorted`). |
| `MemberListService::getAdminQuery()` returns every member of the space, not only its administrators. | The module selects the administrators itself (`RetentionService::adminQuery()`). |
| `Like` has `content_id` (likes of comments too). | One query finds the likes of a content and of its comments. |
| Public content of a space that became private keeps its visibility. | `ContentLabel::canRead()` checks the space too. |
| `File::beforeDelete()` deletes the stored file before the database row, outside a transaction. | Documented limit. |
