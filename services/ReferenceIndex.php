<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use humhub\modules\comment\models\Comment;
use humhub\modules\contentRetention\Module;
use Throwable;
use Yii;
use yii\db\Query;

/**
 * Every link to a content or to a file written in the texts of the platform
 * (Module::$referenceColumns), read once and kept in memory.
 *
 * Searching the texts again for each content takes seconds per content on a
 * large platform. Here all the texts are read one time, and each content is
 * then looked up. The ids are read whole: a link to content 1599 is not a
 * link to content 15.
 *
 * The texts change while a run goes on: update() adds what was written or
 * edited since (edited: at most every Module::$editedTextsSeconds), and
 * everything is read again after MAX_AGE seconds.
 */
class ReferenceIndex
{
    /** Seconds after which the texts are read again. */
    public const MAX_AGE = 900;
    /** A file GUID as HumHub creates it. */
    public const GUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** Rows read at a time: as many as make about BATCH_SIZE bytes. */
    private const MIN_BATCH = 20;
    private const MAX_BATCH = 1000;
    private const BATCH_SIZE = 4 * 1024 * 1024;
    /** Seconds read twice when looking for edited texts. */
    private const OVERLAP = 300;
    /** A table up to this many rows can be read again before each deletion. */
    private const SMALL = 1000;
    /**
     * Places remembered per target. At most two of them do not count for a
     * content (its own text and its own comments), so the third one always
     * does.
     */
    private const MAX_SOURCES = 3;
    /** A place is one integer: the position of the table, then the owner of the text. */
    private const TABLE = 2 ** 48;

    /** @var array<int, int|int[]> content id => places that link it */
    private array $contents = [];
    /** @var array<string, int|int[]> "post/post/view#15" => places */
    private array $pages = [];
    /** @var array<string, int|int[]> GUID as 16 bytes => places */
    private array $files = [];
    /** @var array<int, int|int[]> comment id => places, until its content is known */
    private array $comments = [];

    /** @var string[] tables read, in the order of Module::$referenceColumns */
    private array $tables = [];
    /** @var array<string, int> table => last id read; only tables with an integer key */
    private array $lastIds = [];
    /** @var array<string, int> table => when its edited texts were last searched: start and end */
    private array $readAt = [];
    private array $doneAt = [];
    /** @var array<string, int> table => rows read */
    private array $rows = [];
    private ?int $builtAt = null;
    private ?Throwable $error = null;

    /**
     * @param \Closure(string, string): bool $exists whether a table and a column exist
     */
    public function __construct(private readonly Module $module, private readonly \Closure $exists)
    {
    }

    /**
     * Reads the texts written or edited since the last call. Called right
     * before a deletion.
     *
     * @throws Throwable
     */
    public function update(): void
    {
        if (!$this->load()) {
            return;
        }
        foreach ($this->tables as $table) {
            $this->read($table);
        }
        $this->resolveComments();
    }

    /**
     * The first table with a link to one of the targets, or null.
     *
     * @param string|null $page key of the page of the record, see pageKey()
     * @param string[] $guids files
     * @param array<string, int> $own table => owner whose texts do not count
     *        (the content itself, its own comments)
     * @throws Throwable
     */
    public function find(int $contentId, ?string $page, array $guids, array $own): ?string
    {
        $this->load();
        $places = (array)($this->contents[$contentId] ?? []);
        if ($page !== null) {
            $places = array_merge($places, (array)($this->pages[$page] ?? []));
        }
        foreach ($guids as $guid) {
            $places = array_merge($places, (array)($this->files[self::packGuid($guid)] ?? []));
        }
        $ignored = [];
        foreach ($own as $table => $owner) {
            $position = array_search($table, $this->tables, true);
            if ($position !== false) {
                $ignored[] = $position * self::TABLE + $owner;
            }
        }
        $places = array_diff($places, $ignored);

        return $places === [] ? null : $this->tables[intdiv(min($places), self::TABLE)];
    }

    /**
     * What identifies the page of a record in a link: the last three parts
     * of the route and the id. It is the same with and without pretty URLs,
     * and does not depend on the host, the name of the space or the other
     * parameters. Null when the URL has no parameter "id".
     */
    public static function pageKey(string $url): ?string
    {
        $url = self::normalize($url);
        if (!preg_match('~[?&]id=(\d+)~i', $url, $id)) {
            return null;
        }
        $route = preg_match('~[?&]r=([^&#]+)~i', $url, $r) ? $r[1] : preg_replace('~[?&].*$~s', '', $url);
        $parts = array_filter(explode('/', strtolower(rawurldecode($route))), static fn(string $part) => $part !== '');

        return implode('/', array_slice($parts, -3)) . '#' . (int)$id[1];
    }

    /**
     * Reads every text when that was not done yet, or too long ago.
     *
     * @return bool false when the texts were read right now
     */
    private function load(): bool
    {
        if ($this->error !== null) {
            // Not tried again for each content of the run.
            throw $this->error;
        }
        if ($this->builtAt !== null && time() - $this->builtAt < self::MAX_AGE) {
            return true;
        }
        try {
            $this->build();
        } catch (Throwable $e) {
            // Once more: a lost connection or a deadlock must not hold up
            // every content of the run.
            Yii::warning($e, 'content-retention');
            try {
                $this->build();
            } catch (Throwable $e) {
                $this->error = $e;
                throw $e;
            }
        }

        return false;
    }

    private function build(): void
    {
        $this->builtAt = null;
        $this->contents = $this->pages = $this->files = $this->comments = [];
        $this->tables = $this->lastIds = $this->readAt = $this->doneAt = $this->rows = [];
        foreach ($this->module->referenceColumns as $table => $column) {
            if (($this->exists)($table, $column)) {
                $this->tables[] = $table;
                $this->read($table);
            }
        }
        $this->resolveComments();
        $this->builtAt = time();
    }

    /**
     * Reads the texts of a table that are new since the last call: the rows
     * added, and those edited. Edited rows are known by their updated_at;
     * a table without it is read again from the start when it is small
     * (custom pages), and waits for MAX_AGE when it is not (the wiki, where
     * an edit adds a revision).
     *
     * There is no index on updated_at: finding the edited rows reads the
     * whole table, so it is not done for each deletion of a run.
     */
    private function read(string $table): void
    {
        $schema = Yii::$app->db->getTableSchema($table);
        $key = count($schema->primaryKey) === 1 && $schema->getColumn($schema->primaryKey[0])->phpType === 'integer'
            ? $schema->primaryKey[0] : null;
        $first = !isset($this->readAt[$table]);
        $all = $first || time() - $this->doneAt[$table] >= $this->module->editedTextsSeconds;
        // The rows written while this one reads, or by a server whose clock
        // is late, or committed late, are read again the next time.
        $since = date('Y-m-d H:i:s', ($this->readAt[$table] ?? 0) - self::OVERLAP);
        if ($all) {
            $this->readAt[$table] = time();
        }
        $edited = in_array($schema->getColumn('updated_at')?->type, ['datetime', 'timestamp'], true);
        if ($first || ($all && !$edited && $this->rows[$table] <= self::SMALL)) {
            $this->rows[$table] = $this->readRows($table, $key);
        } elseif ($key !== null) {
            $this->rows[$table] += $this->readRows($table, $key, ['>', $key, $this->lastIds[$table]]);
        }
        if ($all && !$first && $edited) {
            $this->readRows($table, $key, ['>=', 'updated_at', $since]);
        }
        if ($all) {
            $this->doneAt[$table] = time();
        }
    }

    /**
     * Reads the texts of the rows that match, in steps: how many at a time
     * depends on how long they are, so that long pages do not fill the
     * memory.
     */
    private function readRows(string $table, ?string $key, array $condition = []): int
    {
        $column = $this->module->referenceColumns[$table];
        $position = (int)array_search($table, $this->tables, true) * self::TABLE;
        // The texts of the comments belong to their content.
        $owner = $table === Comment::tableName() ? 'content_id' : $key;
        $query = (new Query())
            ->select(array_filter(['text' => $column, 'key' => $key, 'owner' => $owner]))
            ->from($table)
            ->where($condition);
        $count = 0;
        if ($key === null) {
            // Without an integer key the rows cannot be read in steps.
            foreach ($query->batch(self::MIN_BATCH) as $rows) {
                foreach ($rows as $row) {
                    $this->add((string)$row['text'], $position);
                    $count++;
                }
            }

            return $count;
        }
        $query->orderBy([$key => SORT_ASC]);
        $last = 0;
        $limit = self::MIN_BATCH;
        do {
            $rows = (clone $query)->andWhere(['>', $key, $last])->limit($limit)->all();
            $full = count($rows) === $limit;
            $size = 0;
            foreach ($rows as $row) {
                $this->add((string)$row['text'], $position + (int)$row['owner']);
                $last = (int)$row['key'];
                $size += strlen((string)$row['text']);
                $count++;
            }
            $this->lastIds[$table] = max($this->lastIds[$table] ?? 0, $last);
            if ($size < self::BATCH_SIZE / 4) {
                $limit = min(self::MAX_BATCH, $limit * 2);
            } elseif ($size > self::BATCH_SIZE) {
                $limit = max(self::MIN_BATCH, intdiv($limit, 2));
            }
            unset($rows);
        } while ($full);

        return $count;
    }

    /** Remembers the links of a text. */
    private function add(string $text, int $place): void
    {
        // File GUIDs, in any form: file-guid:…, ?guid=…, JSON.
        if (substr_count($text, '-') >= 4 && preg_match_all('~' . self::GUID . '~i', $text, $matches)) {
            foreach ($matches[0] as $guid) {
                self::remember($this->files, self::packGuid($guid), $place);
            }
        }
        if (stripos($text, 'id=') === false) {
            return;
        }
        $text = self::normalize($text);
        // The link to a comment opens the space with contentId=5&commentId=7:
        // what users then copy from the browser.
        if (preg_match_all('~contentId=(\d+)~i', $text, $matches)) {
            foreach ($matches[1] as $id) {
                self::remember($this->contents, (int)$id, $place);
            }
        }
        foreach (preg_split('~[\s"\'<>()\[\]{},;|`\\\\]+|(?=https?://)~i', $text) as $url) {
            $key = self::pageKey($url);
            if ($key === null) {
                continue;
            }
            // The route may hold a # of its own.
            $route = substr($key, 0, (int)strrpos($key, '#'));
            $id = substr($key, strlen($route) + 1);
            if (str_ends_with($route, 'comment/perma')) {
                self::remember($this->comments, (int)$id, $place);
            } elseif ($route === 'perma' || str_ends_with($route, '/perma')) {
                self::remember($this->contents, (int)$id, $place);
            } else {
                self::remember($this->pages, $key, $place);
            }
        }
    }

    /** A link to a comment is a link to its content. */
    private function resolveComments(): void
    {
        foreach (array_chunk(array_keys($this->comments), 1000) as $ids) {
            foreach (Comment::find()->select(['id', 'content_id'])->where(['id' => $ids])->asArray()->all() as $row) {
                foreach ((array)$this->comments[(int)$row['id']] as $place) {
                    self::remember($this->contents, (int)$row['content_id'], $place);
                }
            }
        }
        $this->comments = [];
    }

    private static function remember(array &$map, int|string $key, int $place): void
    {
        $known = $map[$key] ?? null;
        if ($known === null) {
            // One integer in most cases: there can be a million links.
            $map[$key] = $place;
        } elseif ($known !== $place && (!is_array($known) || (count($known) < self::MAX_SOURCES && !in_array($place, $known, true)))) {
            $map[$key] = [...(array)$known, $place];
        }
    }

    /** The slashes and separators of a link written in JSON, HTML or as a parameter. */
    private static function normalize(string $text): string
    {
        return preg_replace(['~\\\\+/|%2F~i', '~&amp;|\\\\+u0026~i'], ['/', '&'], $text);
    }

    private static function packGuid(string $guid): string
    {
        return (string)hex2bin(str_replace('-', '', $guid));
    }
}
