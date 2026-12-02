# Installation

## Requirements

- HumHub 1.19 or later.
- PHP 8.2 or later (the minimum of HumHub 1.19).
- The HumHub cron jobs and queue worker must run: the module works in the
  daily cron run.

## Installing

Copy the module to `protected/modules/content-retention` (or install it from
the Marketplace), then enable it in *Administration → Modules*.

The module starts in **simulation mode** with the age rule off (no space
selected) and the trash period at 0: enabling it changes nothing. Then:

1. Make sure backups of the database and of the file storage are running.
2. Configure the rule and open the **preview** to see which content it would
   take and which checks keep the rest.
3. Switch to *Move to the trash only (never delete)* and look at the *Trash* tab after
   the next daily run. Restore what should stay.
4. Only then switch to *Move to the trash and delete after the waiting period*.

## Disabling

Disabling the module empties its trash (old content is put back as it was,
content deleted by users is handed to HumHub, which deletes it at its next
daily run) and then drops the
module table with its log.

## Running the tests

The tests need Docker. From the module root:

```
bash tests/bin/run-humhub-tests.sh            # unit and functional
bash tests/bin/run-humhub-tests.sh unit --keep  # keep the containers for faster reruns
```

The script starts MariaDB and the official `humhub/humhub:1.19` image (which
ships Codeception and the HumHub test suite), installs the test database,
enables the module and runs the suites. It also creates two minimal tables of
modules that are not part of the core (`report_content`, `gallery_gallery`),
with only the columns the checks read, so that the checks on reports and
gallery covers are tested too.

| Test class | What it covers |
|---|---|
| `unit/RetentionServiceTest` | The lifecycle: quarantine, restore, hand-over to the HumHub trash, deletion by HumHub, trash, runs and statistics |
| `unit/CandidateFinderTest` | The selection: scope, age, flags, states, content already handled |
| `unit/VetoCheckerTest` | Each check that keeps content |
| `unit/UninstallMigrationTest` | The uninstall safety net |
| `unit/ConsoleCommandsTest` | The console commands |
| `unit/ConfigureFormTest` | Defaults, validation and saving of the settings |
| `functional/AdminAccessCest` | Access to the module page, statistics and warnings |

## Development environment and screenshots

`tests/docker-compose.yml` runs a HumHub at http://localhost:8081 with the
module mounted read-only. From the module root:

```
bash tests/bin/dev-setup.sh           # install HumHub, enable the module, add demo data
bash tests/bin/dev-setup.sh --reset   # start over from empty volumes
python tests/bin/take-screenshots.py  # needs Chrome and selenium
```

The demo data (`tests/bin/DemoDataController.php`, registered only in that
container) creates three spaces, two users and posts of the last three
years, runs the module for real and adds a history of daily runs for the
statistics. The administrator account is in `dev-setup.sh` (local
development data only).

The screenshots in English go to `resources/screenshots` and are listed in
`module.json` (the Marketplace shows them); the same screenshots in Italian
go to `resources/screenshots/it`. The script stops when the tab labels are
not in the expected language.

`python tests/bin/build-marketplace-zip.py` builds `content-retention.zip`
for the HumHub Marketplace, without the development tools of `tests/bin`.
