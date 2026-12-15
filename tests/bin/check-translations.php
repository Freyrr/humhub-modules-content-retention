<?php

/**
 * Checks that every language of messages/ translates exactly the texts the
 * module uses: no text missing, none left over, none empty.
 *
 * Usage: php tests/bin/check-translations.php [--list]
 *   --list  prints the texts of the source instead, one per line, as JSON
 *
 * @license AGPL-3.0-or-later
 */

$root = dirname(__DIR__, 2);
$keys = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
    if ($file->getExtension() !== 'php' || preg_match('#^/(tests|vendor|messages)/#', $path)) {
        continue;
    }
    preg_match_all("/Yii::t\\(\\s*'ContentRetentionModule\\.base'\\s*,\\s*'((?:[^'\\\\]|\\\\.)*)'/s", file_get_contents($file->getPathname()), $matches);
    foreach ($matches[1] as $text) {
        $keys[strtr($text, ["\\'" => "'", "\\\\" => "\\"])] = true;
    }
}
$keys = array_keys($keys);
sort($keys);

if (in_array('--list', $argv, true)) {
    echo json_encode($keys, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

$failed = false;
foreach (glob($root . '/messages/*/base.php') as $file) {
    $messages = require $file;
    $language = basename(dirname($file));
    $missing = array_diff($keys, array_keys($messages));
    $extra = array_diff(array_keys($messages), $keys);
    $empty = array_keys(array_filter($messages, static fn($value) => !is_string($value) || trim($value) === ''));
    foreach (['missing' => $missing, 'not used' => $extra, 'empty' => $empty] as $problem => $texts) {
        foreach ($texts as $text) {
            fwrite(STDERR, "$language: $problem: $text\n");
            $failed = true;
        }
    }
}
echo count($keys), " texts\n";
exit($failed ? 1 : 0);
