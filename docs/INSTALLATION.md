# Installation

## Requirements

- HumHub 1.19 or later.
- PHP 8.2 or later (the minimum of HumHub 1.19).
- The HumHub cron jobs and queue worker must run: the module works in the
  daily cron run.

## Installing

Copy the module to `protected/modules/content-retention` (or install it from
the Marketplace), then enable it in *Administration → Modules*.

The module starts in **simulation mode** and no space uses it yet: enabling
it changes nothing. Then:

1. Make sure backups of the database and of the file storage are running.
2. Set the defaults and the limits of the spaces in *Configure*.
3. Enable the module in a space (*Space → Settings → Modules*), or set it to
   *Always activated* for spaces in *Administration → Modules*.
4. Open the **preview** to see which content the rule would list and which
   checks keep the rest.
5. Switch to *List only (never delete)*. After the next daily run the space
   administrators find the list under *Due for deletion* in the space menu.
6. Only then switch to *List and delete after the notice period*. The
   content listed until then gets a full notice period from that day.

## Disabling

Disabling the module in a space releases its list: nothing listed there is
deleted. Disabling or uninstalling the module drops its tables with the log;
the content itself is never changed by that.
