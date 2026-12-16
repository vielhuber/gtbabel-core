<?php
declare(strict_types=1);
namespace gtbabel\core;

use vielhuber\stringhelper\__;
use vielhuber\dbhelper\dbhelper;

class Data
{
    public $data;
    public $db;
    public $table;
    public $stats;

    public $utils;
    public $host;
    public $settings;
    public $tags;
    public $log;

    function __construct(
        ?Utils $utils = null,
        ?Host $host = null,
        ?Settings $settings = null,
        ?Tags $tags = null,
        ?Log $log = null
    ) {
        $this->utils = $utils ?: new Utils();
        $this->host = $host ?: new Host();
        $this->settings = $settings ?: new Settings();
        $this->tags = $tags ?: new Tags();
        $this->log = $log ?: new Log();
    }

    function initDatabase()
    {
        /* we need to connect to the database and initialize the whole database (in case of sqlite) and table */
        /* performance here is not crucial: the following operations take ~2/1000s
         /* (so we can call them on every page load to avoid manually calling setup functions beforehand) */
        /* we chose a flat db structure to avoid expensive joins on every page load */
        /* we store null values as the empty string "" */
        /* furthermore unique indexes (for using INSERT OR REPLACE later on) show a lot of caveats */
        /* one is mainly, that mysql supports only a limited length for the unique index */
        /* therefore we remove duplicates after inserting and don't have to add indexes */
        $this->db = new dbhelper();
        $db_settings = $this->settings->get('database');
        $this->table = $db_settings['table'];

        if ($db_settings['type'] === 'sqlite') {
            $filename = $this->utils->getFileOrFolderWithAbsolutePath($db_settings['filename']);
            if (!file_exists($filename)) {
                if (strpos($filename, '/') !== false) {
                    $path = substr($filename, 0, strrpos($filename, '/'));
                    if ($path != '' && !file_exists($path)) {
                        mkdir($path, 0777, true);
                    }
                }
                file_put_contents($filename, '');
                $this->db->connect('pdo', 'sqlite', $filename);
                $this->db->query(
                    'CREATE TABLE IF NOT EXISTS ' .
                        $this->table .
                        '(
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            str TEXT NOT NULL,
                            context VARCHAR(20) NOT NULL,
                            lng_source VARCHAR(20) NOT NULL,
                            lng_target VARCHAR(20) NOT NULL,
                            trans TEXT NOT NULL,
                            added TEXT NOT NULL,
                            checked INTEGER NOT NULL,
                            shared INTEGER NOT NULL,
                            discovered_last_time TEXT,
                            discovered_last_url_orig TEXT,
                            discovered_last_url TEXT,
                            translated_by TEXT
                        )'
                );
            } else {
                $this->db->connect('pdo', 'sqlite', $filename);
            }
        } else {
            if (isset($db_settings['port'])) {
                $port = $db_settings['port'];
            } elseif ($db_settings['type'] === 'mysql') {
                $port = 3306;
            } elseif ($db_settings['type'] === 'postgres') {
                $port = 5432;
            }
            $this->db->connect(
                'pdo',
                $db_settings['type'],
                $db_settings['host'],
                $db_settings['username'],
                $db_settings['password'],
                $db_settings['database'],
                $port
            );
            $this->db->query(
                'CREATE TABLE IF NOT EXISTS ' .
                    $this->table .
                    '(
                        id BIGINT PRIMARY KEY AUTO_INCREMENT,
                        str TEXT NOT NULL,
                        context VARCHAR(20) NOT NULL,
                        lng_source VARCHAR(20) NOT NULL,
                        lng_target VARCHAR(20) NOT NULL,
                        trans TEXT NOT NULL,
                        added TEXT NOT NULL,
                        checked TINYINT NOT NULL,
                        shared TINYINT NOT NULL,
                        discovered_last_time TEXT,
                        discovered_last_url_orig TEXT,
                        discovered_last_url TEXT,
                        translated_by TEXT
                    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );
        }
    }

    function preloadDataInCache()
    {
        $this->data = [
            'cache' => [],
            'cache_reverse' => [],
            'checked_strings' => [],
            'save' => []
        ];

        if ($this->db !== null) {
            $conflicts = [];
            $lastId = 0;
            do {
                $result = $this->db->fetch_all(
                    'SELECT id, str, trans, lng_source, lng_target, context, checked FROM ' .
                        $this->table .
                        ' WHERE id > ? ORDER BY id ASC LIMIT 1000',
                    $lastId
                );
                $count = count($result);
                foreach ($result as $result__value) {
                    $source = $result__value['lng_source'] ?? '';
                    $target = $result__value['lng_target'] ?? '';
                    $context = $result__value['context'] ?? '';
                    $key = $this->translationKey($result__value['str'], $context);
                    $reverseKey = $this->translationKey($result__value['trans'], $context);
                    $previous = $this->data['cache'][$source][$target][$context][$key] ?? '';
                    if ($context === 'slug' && $previous !== '' && strpbrk($key, "/?# \t\r\n") === false) {
                        if (
                            $result__value['trans'] !== '' &&
                            $this->translationKey($previous, $context) !== $reverseKey
                        ) {
                            $conflicts[] = [
                                'Conflicting source slug',
                                $source,
                                $target,
                                $key,
                                $previous,
                                $result__value['trans']
                            ];
                        }
                    } else {
                        $this->data['cache'][$source][$target][$context][$key] = $result__value['trans'];
                        $this->data['checked_strings'][$source][$target][$context][$key] =
                            $result__value['checked'] == '1';
                    }

                    $lastId = $result__value['id'];
                    if ($context === 'slug' && $reverseKey === '') {
                        // An empty target can have more than one source.
                        $this->data['cache_reverse'][$source][$target][$context][''][$key] = $result__value['str'];
                        continue;
                    }
                    $previous = $this->data['cache_reverse'][$source][$target][$context][$reverseKey] ?? null;
                    if (
                        $context === 'slug' &&
                        $reverseKey !== '' &&
                        strpbrk($reverseKey, "/?# \t\r\n") === false &&
                        $previous !== null
                    ) {
                        if ($previous !== false && $this->translationKey($previous, $context) !== $key) {
                            $conflicts[] = [
                                'Conflicting translated slug',
                                $source,
                                $target,
                                $reverseKey,
                                $previous,
                                $result__value['str']
                            ];
                            $this->data['cache_reverse'][$source][$target][$context][$reverseKey] = false;
                        }
                    } else {
                        $this->data['cache_reverse'][$source][$target][$context][$reverseKey] = $result__value['str'];
                    }
                }
                unset($result, $result__value);
            } while ($count === 1000);
            $this->log->logSlugConflicts($conflicts);
        }
    }

    private function translationKey(string $str, ?string $context): string
    {
        $str = html_entity_decode($str);
        if ($context !== 'slug' || strpbrk($str, "/?# \t\r\n") !== false || preg_match('/%(?![0-9a-f]{2})/i', $str)) {
            return $str;
        }

        return preg_replace_callback(
            '/%[0-9a-f]{2}|[\x80-\xff]/i',
            static function ($match) {
                $value = $match[0];
                if ($value[0] !== '%') {
                    return rawurlencode($value);
                }
                $decoded = rawurldecode($value);
                return preg_match('/^[a-z0-9._~-]$/iD', $decoded) ? $decoded : strtoupper($value);
            },
            $str
        );
    }

    function saveCacheToDatabase($set_discovered_last_url = true)
    {
        if ($this->settings->get('auto_add_translations') === false) {
            return;
        }

        // prepare args
        $date = $this->utils->getCurrentTime();

        if ($set_discovered_last_url === true) {
            $discovered_last_url_orig = $this->host->getCurrentUrlWithArgsConverted();
            $discovered_last_url = $this->host->getCurrentUrlWithArgs();
            foreach (['discovered_last_url_orig', 'discovered_last_url'] as $url__value) {
                // extract path
                ${$url__value} = $this->host->getPathWithPrefixFromUrl(${$url__value});
                // strip server sided requests initiated by auto translation
                $pos = strpos(${$url__value}, '?');
                if ($pos !== false) {
                    $args = explode('&', substr(${$url__value}, $pos + 1));
                    foreach ($args as $args__key => $args__value) {
                        if (strpos($args__value, 'gtbabel_') === 0) {
                            unset($args[$args__key]);
                        }
                    }
                    ${$url__value} = substr(${$url__value}, 0, $pos);
                    if (!empty($args)) {
                        ${$url__value} .= '?' . implode('&', $args);
                    }
                }
                // trim
                ${$url__value} = '/' . trim(${$url__value}, '/');
            }
        } else {
            $discovered_last_url_orig = null;
            $discovered_last_url = null;
        }

        // insert batch wise (because sqlite has limits)
        if (!empty($this->data['save']['insert'])) {
            $batch_size = 100;
            for ($batch_cur = 0; $batch_cur * $batch_size < count($this->data['save']['insert']); $batch_cur++) {
                $query = '';
                $query .= 'INSERT';
                $query .=
                    ' INTO ' .
                    $this->table .
                    ' (str, context, lng_source, lng_target, trans, added, checked, shared, discovered_last_time, discovered_last_url_orig, discovered_last_url, translated_by) VALUES ';
                $query_q = [];
                $query_a = [];
                foreach ($this->data['save']['insert'] as $save__key => $save__value) {
                    if ($save__key < $batch_size * $batch_cur || $save__key >= $batch_size * ($batch_cur + 1)) {
                        continue;
                    }
                    $query_q[] = '(?,?,?,?,?,?,?,?,?,?,?,?)';
                    $query_a = array_merge($query_a, [
                        $save__value['str'],
                        $save__value['context'] ?? '',
                        $save__value['lng_source'],
                        $save__value['lng_target'],
                        $save__value['trans'],
                        $date,
                        $save__value['checked'],
                        $save__value['shared'],
                        $date,
                        $discovered_last_url_orig,
                        $discovered_last_url,
                        $save__value['translated_by']
                    ]);
                }
                $query .= implode(',', $query_q);
                $this->db->query($query, $query_a);
            }
            $columns = ['str', 'context', 'lng_source', 'lng_target'];
            if ($this->db->connect->engine === 'mysql') {
                $columns = array_map(fn($column) => 'MD5(' . $column . ')', $columns);
            }
            $columns = implode(', ', $columns);
            $contextColumn = $this->db->connect->engine === 'mysql' ? $this->caseSensitiveCol('context') : 'context';
            // Distinct published slugs can be aliases for the same source.
            do {
                $deleted = $this->db->query(
                    'DELETE FROM ' .
                        $this->table .
                        ' WHERE id IN (SELECT id FROM (
                        SELECT MIN(id) AS id FROM ' .
                        $this->table .
                        ' GROUP BY ' .
                        $columns .
                        ', CASE WHEN ' .
                        $contextColumn .
                        ' = ? THEN ' .
                        ($this->db->connect->engine === 'mysql' ? 'MD5(trans)' : 'trans') .
                        ' END HAVING COUNT(*) > 1
                        UNION ALL
                        SELECT MIN(CASE WHEN LENGTH(trans) = 0 THEN id END) FROM ' .
                        $this->table .
                        ' WHERE ' .
                        $contextColumn .
                        ' = ? GROUP BY ' .
                        $columns .
                        ' HAVING MIN(LENGTH(trans)) = 0 AND MAX(LENGTH(trans)) > 0
                    ) AS duplicates)',
                    'slug',
                    'slug'
                );
            } while ($deleted > 0);
            unset($this->data['save']['insert']);
        }
        if (!empty($this->data['save']['discovered'])) {
            $batch_size = 100;
            for ($batch_cur = 0; $batch_cur * $batch_size < count($this->data['save']['discovered']); $batch_cur++) {
                $query =
                    '
                    UPDATE ' .
                    $this->table .
                    ' SET
                    shared = (CASE WHEN discovered_last_url_orig <> ? THEN 1 ELSE shared END),
                    ' .
                    ($this->settings->get('auto_set_discovered_strings_checked') === true ? 'checked = 1,' : '') .
                    '
                    discovered_last_time = ?,
                    discovered_last_url_orig = ?,
                    discovered_last_url = ?
                    WHERE
                ';
                $query_q = [];
                $query_a = [];
                $query_a = array_merge($query_a, [
                    $discovered_last_url_orig,
                    $date,
                    $discovered_last_url_orig,
                    $discovered_last_url
                ]);
                foreach ($this->data['save']['discovered'] as $save__key => $save__value) {
                    if ($save__key < $batch_size * $batch_cur || $save__key >= $batch_size * ($batch_cur + 1)) {
                        continue;
                    }
                    $query_q[] =
                        $this->caseSensitiveCol('str') . ' = ? AND context = ? AND lng_source = ? AND lng_target = ?';
                    $query_a = array_merge($query_a, [
                        $save__value['str'],
                        $save__value['context'] ?? '',
                        $save__value['lng_source'],
                        $save__value['lng_target']
                    ]);
                }
                $query .= '(' . implode(') OR (', $query_q) . ')';
                $this->db->query($query, $query_a);
            }
        }
    }

    function caseSensitiveCol($col)
    {
        if ($this->db->connect->engine === 'sqlite') {
            return $col;
        }
        return 'BINARY ' . $col;
    }

    function trackDiscovered($str, $lng_source, $lng_target, ?string $context = null)
    {
        if (!($this->settings->get('discovery_log') == '1')) {
            return;
        }
        if ($this->host->contentTranslationIsDisabledForCurrentUrl()) {
            return;
        }
        $this->data['save']['discovered'][] = [
            'str' => $str,
            'context' => $context,
            'lng_source' => $lng_source,
            'lng_target' => $lng_target
        ];
    }

    function getExistingTranslationFromCache($str, $lng_source, $lng_target, ?string $context = null, &$meta = [])
    {
        $key = $this->translationKey((string) $str, $context);
        $return = $this->data['cache'][$lng_source][$lng_target][$context ?? ''][$key] ?? false;
        if ($str === '' || $str === null || $return === '') {
            $return = false;
        }
        if ($context === 'slug' && $return !== false) {
            $source = $this->getExistingTranslationReverseFromCache($return, $lng_source, $lng_target, $context);
            if ($source !== false && $this->translationKey($source, $context) === $key) {
                $str = $source;
            }
        }
        $this->trackDiscovered($str, $lng_source, $lng_target, $context);
        $meta[] = [
            'str' => $str,
            'lng_source' => $lng_source,
            'lng_target' => $lng_target,
            'context' => $context,
            'trans' => $return !== false ? $return : null
        ];
        return $return;
    }

    function getExistingTranslationReverseFromCache($str, $lng_source, $lng_target, ?string $context = null)
    {
        if ($str === '' || $str === null) {
            return false;
        }
        $source =
            $this->data['cache_reverse'][$lng_source][$lng_target][$context ?? ''][
                $this->translationKey((string) $str, $context)
            ] ?? '';
        if ($context === 'slug' && $source === false) {
            if ($this->db === null) {
                return false;
            }
            $sources = $this->db->fetch_col(
                'SELECT str FROM ' .
                    $this->table .
                    ' WHERE ' .
                    ($this->db->connect->engine === 'mysql' ? $this->caseSensitiveCol('trans') : 'trans') .
                    ' = ? AND context = ? AND lng_source = ? AND lng_target = ? ORDER BY id ASC',
                $str,
                $context,
                $lng_source,
                $lng_target
            );
            foreach ($sources as $source) {
                if ($this->translationKey($source, $context) !== $this->translationKey($sources[0], $context)) {
                    return false;
                }
            }
            return $sources[0] ?? false;
        }
        return $source !== '' ? $source : false;
    }

    function getTranslationFromDatabase(
        $str,
        ?string $context = null,
        ?string $lng_source = null,
        ?string $lng_target = null
    ) {
        return $this->db->fetch_row(
            'SELECT * FROM ' .
                $this->table .
                ' WHERE ' .
                $this->caseSensitiveCol('str') .
                ' = ? AND context = ? AND lng_source = ? AND lng_target = ?',
            $str,
            $context ?? '',
            $lng_source,
            $lng_target
        );
    }

    function getTranslationsFromDatabase()
    {
        return $this->db->fetch_all('SELECT * FROM ' . $this->table . ' ORDER BY id ASC');
    }

    function getTranslationCountFromDatabase(
        $lng_target = null,
        $checked = null,
        $discovered_last_time = null,
        $exclude_contexts = null
    ) {
        $query = 'SELECT COUNT(*) FROM ' . $this->table;
        $args = [];
        if ($lng_target !== null || $checked !== null || $discovered_last_time !== null) {
            $query .= ' WHERE ';
            $query_and = [];
            if ($exclude_contexts !== null) {
                $query_and[] =
                    'context NOT IN (' .
                    implode(
                        ',',
                        array_map(function () {
                            return '?';
                        }, $exclude_contexts)
                    ) .
                    ')';
                $args = array_merge($args, $exclude_contexts);
            }
            if ($lng_target !== null) {
                $query_and[] = 'lng_target = ?';
                $args[] = $lng_target;
            }
            if ($checked !== null) {
                $query_and[] = 'checked = ?';
                $args[] = $checked === true ? 1 : 0;
            }
            if ($discovered_last_time !== null) {
                $query_and[] = 'discovered_last_time >= ?';
                $args[] = $discovered_last_time;
            }
            $query .= implode(' AND ', $query_and);
        }
        try {
            $count = $this->db->fetch_var($query, $args);
        } catch (\Exception $e) {
            $count = 0;
        }
        $count = intval($count);
        return $count;
    }

    function getGroupedTranslationsFromDatabase(
        $lng_target = null,
        $order_by_string = true,
        $urls = null,
        $time = null,
        $search_term = null,
        $context = null,
        $shared = null,
        $checked = null,
        $take = null,
        $skip = null,
        $exclude_contexts = null
    ) {
        $data = [];

        /* the following approach is (surprisingly) much faster than a group by / join of a lot of columns via sql */
        $query = 'SELECT * FROM ' . $this->table . '';
        $query_args = [];
        if ($lng_target !== null) {
            if (is_array($lng_target)) {
                $query .= ' WHERE lng_target IN (?)';
                $query_args = $lng_target;
            } else {
                $query .= ' WHERE lng_target = ?';
                $query_args[] = $lng_target;
            }
        }
        $query .= ' ORDER BY id ASC';
        $result = $this->db->fetch_all($query, $query_args);
        $data_grouped = [];
        if (!empty($result)) {
            foreach ($result as $result__key => $result__value) {
                $data_grouped[$result__value['str']][$result__value['context']]['lng_source'] =
                    $result__value['lng_source'];
                $data_grouped[$result__value['str']][$result__value['context']][$result__value['lng_source']] =
                    $result__value['str'];
                $data_grouped[$result__value['str']][$result__value['context']]['context'] = $result__value['context'];
                if (!isset($data_grouped[$result__value['str']][$result__value['context']]['shared'])) {
                    $data_grouped[$result__value['str']][$result__value['context']]['shared'] = 0;
                }
                if ($result__value['shared'] == 1) {
                    $data_grouped[$result__value['str']][$result__value['context']]['shared'] = 1;
                }
                if (!isset($data_grouped[$result__value['str']][$result__value['context']]['order'])) {
                    $data_grouped[$result__value['str']][$result__value['context']]['order'] = $result__key;
                }
                $data_grouped[$result__value['str']][$result__value['context']][$result__value['lng_target']] =
                    $result__value['trans'];
                $data_grouped[$result__value['str']][$result__value['context']][
                    $result__value['lng_target'] . '_added'
                ] = $result__value['added'];
                $data_grouped[$result__value['str']][$result__value['context']][
                    $result__value['lng_target'] . '_checked'
                ] = $result__value['checked'];
                $data_grouped[$result__value['str']][$result__value['context']][
                    $result__value['lng_target'] . '_shared'
                ] = $result__value['shared'];
                $data_grouped[$result__value['str']][$result__value['context']][
                    $result__value['lng_target'] . '_discovered_last_time'
                ] = $result__value['discovered_last_time'];
                $data_grouped[$result__value['str']][$result__value['context']][
                    $result__value['lng_target'] . '_discovered_last_url_orig'
                ] = $result__value['discovered_last_url_orig'];
                // put this in source lng also
                $data_grouped[$result__value['str']][$result__value['context']]['discovered_last_url_orig'] =
                    $result__value['discovered_last_url_orig'];
                $data_grouped[$result__value['str']][$result__value['context']][
                    $result__value['lng_target'] . '_discovered_last_url'
                ] = $result__value['discovered_last_url'];
                $data_grouped[$result__value['str']][$result__value['context']][
                    $result__value['lng_target'] . '_translated_by'
                ] = $result__value['translated_by'];
            }
        }
        foreach ($data_grouped as $data_grouped__value) {
            foreach ($data_grouped__value as $data_grouped__value__value) {
                $data[] = $data_grouped__value__value;
            }
        }

        $lng_source = $this->settings->getSourceLanguageCode();
        usort($data, function ($a, $b) use ($order_by_string, $lng_source) {
            /*
            order_by_string = true (url is not set)
                context
                str
            order_by_string = false (url is set)
                shared
                context
                order
            */
            if ($order_by_string === false) {
                if ($a['shared'] !== $b['shared']) {
                    return $a['shared'] < $b['shared'] ? -1 : 1;
                }
            }
            if ($a['context'] != $b['context']) {
                if ($a['context'] == '') {
                    return -1;
                }
                if ($b['context'] == '') {
                    return 1;
                }
                if ($a['context'] === 'slug') {
                    return -1;
                }
                if ($b['context'] === 'slug') {
                    return 1;
                }
                if ($a['context'] === 'title') {
                    return -1;
                }
                if ($b['context'] === 'title') {
                    return 1;
                }
                if ($a['context'] === 'description') {
                    return -1;
                }
                if ($b['context'] === 'description') {
                    return 1;
                }
                return strnatcasecmp($a['context'], $b['context']);
            }
            if ($order_by_string === true) {
                return strnatcasecmp(
                    isset($a[$lng_source]) && $a[$lng_source] != '' ? $a[$lng_source] : '',
                    isset($b[$lng_source]) && $b[$lng_source] != '' ? $b[$lng_source] : ''
                );
            } else {
                return $a['order'] - $b['order'];
            }
        });
        foreach ($data as $data__key => $data__value) {
            unset($data[$data__key]['order']);
        }

        // filter

        if ($urls !== null && $time !== null) {
            $discovery_strings = $this->discoveryLogGetAfter($time, $urls, false);
            $discovery_strings_index = array_map(function ($discovery_strings__value) {
                return __::encode_data([$discovery_strings__value['str'], $discovery_strings__value['context']]);
            }, $discovery_strings);
            foreach ($data as $data__key => $data__value) {
                if (
                    !in_array(
                        __::encode_data([$data__value[$data__value['lng_source']], $data__value['context']]),
                        $discovery_strings_index
                    )
                ) {
                    unset($data[$data__key]);
                }
            }
        }

        if ($search_term !== null && trim($search_term) != '') {
            foreach ($data as $data__key => $data__value) {
                $found = false;
                foreach ($this->settings->getSelectedLanguageCodes() as $languages__value) {
                    if (
                        @$data__value[$languages__value] != '' &&
                        (mb_stripos($data__value[$languages__value], $search_term) !== false ||
                            mb_stripos(htmlspecialchars_decode($data__value[$languages__value]), $search_term) !==
                                false)
                    ) {
                        $found = true;
                        break;
                    }
                }
                if ($found === false) {
                    unset($data[$data__key]);
                }
            }
        }

        if ($context !== null) {
            foreach ($data as $data__key => $data__value) {
                if ($data__value['context'] != $context) {
                    unset($data[$data__key]);
                }
            }
        }

        if ($exclude_contexts !== null) {
            foreach ($data as $data__key => $data__value) {
                if (in_array($data__value['context'], $exclude_contexts)) {
                    unset($data[$data__key]);
                }
            }
        }

        if ($shared !== null && $shared !== '') {
            if ($shared === false) {
                $shared = '0';
            }
            if ($shared === true) {
                $shared = '1';
            }
            foreach ($data as $data__key => $data__value) {
                if (
                    ($shared == '0' && $data__value['shared'] == '1') ||
                    ($shared == '1' && $data__value['shared'] != '1')
                ) {
                    unset($data[$data__key]);
                }
            }
        }

        if ($checked !== null && $checked !== '') {
            if ($checked === false) {
                $checked = '0';
            }
            if ($checked === true) {
                $checked = '1';
            }
            foreach ($data as $data__key => $data__value) {
                $all_checked = true;
                foreach ($data__value as $data__value__key => $data__value__value) {
                    if (strpos($data__value__key, 'checked') === false) {
                        continue;
                    }
                    if ($data__value__value != '1') {
                        $all_checked = false;
                        break;
                    }
                }
                if (($all_checked === true && $checked == '0') || ($all_checked !== true && $checked == '1')) {
                    unset($data[$data__key]);
                }
            }
        }

        // pagination
        $count = count($data);
        if ($take !== null) {
            $data = array_slice($data, $skip === null ? 0 : $skip, $take);
        }

        return ['data' => $data, 'count' => $count];
    }

    function editTranslation(
        $str,
        $context,
        $lng_source,
        $lng_target,
        $trans = null,
        $checked = null,
        $shared = null,
        $added = null,
        $discovered_last_time = null,
        $discovered_last_url_orig = null,
        $discovered_last_url = null,
        $translated_by = null,
        $update_only = false
    ) {
        $success = false;

        $gettext = $this->getTranslationFromDatabase($str, $context, $lng_source, $lng_target);
        if ($context === 'slug') {
            $key = $this->translationKey((string) $str, $context);
            $taken = [];
            foreach (
                $this->db->fetch_all(
                    'SELECT id, str, trans FROM ' .
                        $this->table .
                        ' WHERE context = ? AND lng_source = ? AND lng_target = ? ORDER BY id ASC',
                    $context,
                    $lng_source,
                    $lng_target
                )
                as $row
            ) {
                if ($this->translationKey($row['str'], $context) !== $key) {
                    $taken[$this->translationKey($row['trans'], $context)] = true;
                } elseif (($gettext['str'] ?? null) !== (string) $str || $row['str'] === (string) $str) {
                    if (($gettext['trans'] ?? '') === '') {
                        $gettext = $row;
                    } elseif (
                        $row['trans'] !== '' &&
                        $this->translationKey($gettext['trans'], $context) !==
                            $this->translationKey($row['trans'], $context)
                    ) {
                        $this->log->generalLog('Ambiguous slug edit', $lng_source, $lng_target, $str);
                        return false;
                    }
                }
            }
            if (
                $trans != '' &&
                $this->translationKey((string) $trans, $context) ===
                    $this->translationKey($gettext['trans'] ?? '', $context)
            ) {
                $trans = $gettext['trans'];
            } elseif ($trans != '') {
                for ($counter = 2; isset($taken[$this->translationKey((string) $trans, $context)]); $counter++) {
                    if ($counter > 2) {
                        $trans = mb_substr($trans, 0, mb_strrpos($trans, '-'));
                    }
                    $trans .= '-' . $counter;
                }
            }
        }

        if ($update_only === true && empty($gettext)) {
            return false;
        }

        if (!empty($gettext)) {
            // delete
            if ($trans === '') {
                $this->db->delete($this->table, ['id' => $gettext['id']]);
            }
            // update
            else {
                if ($trans !== null) {
                    $this->db->update($this->table, ['trans' => $trans], ['id' => $gettext['id']]);
                }
                foreach (['checked', 'shared'] as $cols__value) {
                    if (${$cols__value} !== null) {
                        $this->db->update(
                            $this->table,
                            [$cols__value => ${$cols__value} === true || ${$cols__value} == 1 ? 1 : 0],
                            ['id' => $gettext['id']]
                        );
                    }
                }
                foreach (
                    [
                        'added',
                        'discovered_last_time',
                        'discovered_last_url_orig',
                        'discovered_last_url',
                        'translated_by'
                    ]
                    as $cols__value
                ) {
                    if (${$cols__value} !== null) {
                        $this->db->update($this->table, [$cols__value => ${$cols__value}], ['id' => $gettext['id']]);
                    }
                }
            }
            $success = true;
        }

        // create
        else {
            $this->db->insert($this->table, [
                'str' => $str,
                'context' => $context ?? '',
                'lng_source' => $lng_source,
                'lng_target' => $lng_target,
                'trans' => $trans ?? '',
                'added' => $added ?? $this->utils->getCurrentTime(),
                'checked' => $checked === true || $checked == 1 ? 1 : 0,
                'shared' => $shared === true || $shared == 1 ? 1 : 0,
                'discovered_last_time' => $discovered_last_time,
                'discovered_last_url_orig' => $discovered_last_url_orig,
                'discovered_last_url' => $discovered_last_url,
                'translated_by' => $translated_by
            ]);
            $success = true;
        }

        return $success;
    }

    function setAllStringsToChecked()
    {
        $this->db->query('UPDATE ' . $this->table . ' SET checked = ?', 1);
        return true;
    }

    function deleteUncheckedStrings()
    {
        $this->db->query('DELETE FROM ' . $this->table . ' WHERE checked = ?', 0);
        return true;
    }

    function bulkEdit($action, ?string $lng = null, ?bool $checked = null)
    {
        if (!in_array($action, ['delete', 'uncheck', 'check'])) {
            die();
        }
        if ($lng !== null && !in_array($lng, $this->settings->getSelectedLanguageCodesWithoutSource())) {
            die();
        }
        if (!in_array($checked, [null, true, false])) {
            die();
        }
        $query = '';
        $args = [];
        if ($action === 'delete') {
            $query .= 'DELETE FROM ' . $this->table;
        } else {
            $query .= 'UPDATE ' . $this->table . ' SET checked = ?';
            $args[] = $action === 'uncheck' ? 0 : 1;
        }
        if ($lng !== null || $checked !== null) {
            $query .= ' WHERE ';
        }
        if ($lng !== null) {
            $query .= 'lng_target = ?';
            $args[] = $lng;
        }
        if ($lng !== null && $checked !== null) {
            $query .= ' AND ';
        }
        if ($checked !== null) {
            $query .= 'checked = ?';
            $args[] = $checked;
        }
        $this->db->query($query, $args);
        return true;
    }

    function editCheckedValue($str, $context, $lng_source, $lng_target, $checked)
    {
        $this->db->query(
            'UPDATE ' .
                $this->table .
                ' SET checked = ? WHERE ' .
                $this->caseSensitiveCol('str') .
                ' = ? AND context = ? AND lng_source = ? AND lng_target = ?',
            $checked === true ? 1 : 0,
            $str,
            $context ?? '',
            $lng_source,
            $lng_target
        );
        return true;
    }

    function resetSharedValues()
    {
        $this->db->query('UPDATE ' . $this->table . ' SET shared = ?', 0);
    }

    function getDistinctContexts()
    {
        return $this->db->fetch_col('SELECT DISTINCT context FROM ' . $this->table . ' ORDER BY context');
    }

    function deleteStringFromDatabase($str, $context, $lng_source, ?string $lng_target = null)
    {
        $args = [];
        $args['str'] = $str;
        $args['context'] = $context ?? '';
        $args['lng_source'] = $lng_source;
        if ($lng_target !== null) {
            $args['lng_target'] = $lng_target;
        }
        $this->db->delete($this->table, $args);
        return true;
    }

    function addTranslationToDatabaseAndToCache(
        $str,
        $trans,
        $lng_source,
        $lng_target,
        $context = null,
        $translated_by_current_service = true,
        &$meta = []
    ) {
        if ($lng_target === $lng_source) {
            return;
        }
        if ($this->settings->get('auto_add_translations') === false) {
            return;
        }
        $key = $this->translationKey((string) $str, $context);
        if ($context === 'slug') {
            $existing = $this->data['cache'][$lng_source][$lng_target][$context][$key] ?? null;
            if ($existing !== null && ($existing !== '' || $trans === '')) {
                return;
            }
            if ($existing === '') {
                $str = $this->data['cache_reverse'][$lng_source][$lng_target][$context][''][$key] ?? $str;
            }
        }
        // enhance meta (only add translation to previously by lookup added string)
        foreach ($meta as $meta__key => $meta__value) {
            if (
                ($meta__value['str'] === $str ||
                    ($context === 'slug' && $this->translationKey((string) $meta__value['str'], $context) === $key)) &&
                $meta__value['lng_source'] === $lng_source &&
                $meta__value['lng_target'] === $lng_target &&
                $meta__value['context'] === $context
            ) {
                $meta[$meta__key]['str'] = $str;
                $meta[$meta__key]['trans'] = $trans;
            }
        }
        $this->data['save']['insert'][] = [
            'str' => $str,
            'context' => $context ?? '',
            'lng_source' => $lng_source,
            'lng_target' => $lng_target,
            'trans' => $trans,
            'checked' => $this->settings->get('auto_set_new_strings_checked') === true ? 1 : 0,
            'shared' => 0,
            'translated_by' =>
                $translated_by_current_service === true && $this->settings->get('auto_translation') === true
                    ? $this->settings->getAutoTranslationService($lng_target)
                    : null
        ];
        $this->data['cache'][$lng_source][$lng_target][$context ?? ''][$key] = $trans;
        if ($context === 'slug' && $trans === '') {
            $this->data['cache_reverse'][$lng_source][$lng_target][$context][''][$key] = $str;
            return;
        }
        $this->data['cache_reverse'][$lng_source][$lng_target][$context ?? ''][
            $this->translationKey((string) $trans, $context)
        ] = $str;
    }

    function translateInlineLinks($data, &$meta = [])
    {
        foreach ($data as $data__key => $data__value) {
            $data[$data__key] = $this->prepareTranslationAndAddDynamicallyIfNeeded(
                $data__value,
                $this->settings->getSourceLanguageCode(),
                $this->getCurrentLanguageCode(),
                $this->autoDetermineContext($data__value),
                $meta
            );
        }
        return $data;
    }

    function resetTranslations()
    {
        if ($this->db->connect->engine === 'sqlite') {
            @unlink($this->utils->getFileOrFolderWithAbsolutePath($this->settings->get('database')['filename']));
        } else {
            $this->db->delete_table($this->table);
        }
    }

    function clearTable(?string $lng_source = null, ?string $lng_target = null)
    {
        if ($lng_source === null && $lng_target === null) {
            $this->db->clear($this->table);
        } else {
            $args = [];
            if ($lng_source !== null) {
                $args['lng_source'] = $lng_source;
            }
            if ($lng_target !== null) {
                $args['lng_target'] = $lng_target;
            }
            $this->db->delete($this->table, $args);
        }
    }

    function discoveryLogGet(
        ?string $time = null,
        $after = true,
        ?string $url = null,
        $slim_output = true,
        $delete = false
    ) {
        if ($this->db === null) {
            return;
        }
        $urls = null;
        if ($url !== null) {
            if (is_array($url)) {
                $urls = $url;
            }
            if (is_string($url)) {
                $urls = [$url];
            }
        }
        if ($urls !== null) {
            $urls = array_map(function ($urls__value) {
                return trim($this->host->getPathWithPrefixFromUrl($urls__value), '/');
            }, $urls);
        }
        $query = '';
        if ($delete === false) {
            $query .= 'SELECT';
            if ($slim_output === false) {
                $query .= ' *';
            } else {
                $query .= ' str, context';
            }
        } else {
            $query .= 'DELETE';
        }
        $query .= ' FROM ' . $this->table . ' WHERE 1=1';
        $args = [];
        if ($urls !== null) {
            $query .=
                ' AND ' .
                ($this->db->connect->engine === 'sqlite'
                    ? 'TRIM(discovered_last_url,\'/\')'
                    : 'TRIM(\'/\' FROM discovered_last_url)') .
                ' IN (' .
                str_repeat('?,', count($urls) - 1) .
                '?)';
            $args = array_merge($args, $urls);
        }
        if ($time !== null) {
            $query .= ' AND discovered_last_time ' . ($after === true ? '>=' : '<') . ' ?';
            $args[] = $time;
        }
        if ($delete === false) {
            $query .= ' ORDER BY context ASC, discovered_last_time ASC';
        }

        if ($delete === false) {
            return $this->db->fetch_all($query, $args);
        } else {
            return $this->db->query($query, $args);
        }
    }

    function discoveryLogGetAfter(?string $time = null, ?string $url = null, $slim_output = true)
    {
        return $this->discoveryLogGet($time, true, $url, $slim_output, false);
    }

    function discoveryLogGetBefore(?string $time = null, ?string $url = null, $slim_output = true)
    {
        return $this->discoveryLogGet($time, false, $url, $slim_output, false);
    }

    function discoveryLogDeleteAfter(?string $time = null, ?string $url = null)
    {
        return $this->discoveryLogGet($time, true, $url, false, true);
    }

    function discoveryLogDeleteBefore(?string $time = null, ?string $url = null)
    {
        return $this->discoveryLogGet($time, false, $url, false, true);
    }

    function getCurrentLanguageCode()
    {
        // hard set
        if ($this->settings->get('lng_target') !== null) {
            return $this->settings->get('lng_target');
        }

        // if is static file (and nothing is redirected to prefix), determine from referer
        if ($this->host->currentUrlIsStaticFile()) {
            return $this->host->getRefererLanguageCode();
        }

        // dynamically determine from url
        return $this->host->getLanguageCodeFromUrl($this->host->getCurrentUrlWithArgs());
    }

    function getCurrentLanguageLabel()
    {
        return $this->settings->getLabelForLanguageCode($this->getCurrentLanguageCode());
    }

    function getExcludedLanguages(?string $url = null): array
    {
        return __::hook_fire('gtbabel_excluded_languages', ['url' => $url, 'languages' => []])['languages'];
    }

    function getLanguagePickerData(
        $with_args = true,
        ?string $cur_url = null,
        $hide_active = false,
        ?array $excluded = null
    ) {
        $data = [];
        if (!$this->host->responseCodeIsSuccessful()) {
            return $data;
        }
        if ($cur_url === null) {
            $cur_url = $with_args === true ? $this->host->getCurrentUrlWithArgs() : $this->host->getCurrentUrl();
        }
        $current = $this->getCurrentLanguageCode();
        $excluded ??= $this->getExcludedLanguages();
        foreach ($this->settings->getSelectedLanguageCodesLabels() as $languages__key => $languages__value) {
            if (($hide_active === true && $current === $languages__key) || in_array($languages__key, $excluded, true)) {
                continue;
            }
            if (__::hook_fire('gtbabel_hide_languagepicker_entry', $languages__key) === true) {
                continue;
            }
            if ($this->settings->isLanguageHidden($languages__key)) {
                continue;
            }
            $trans_url = $this->getUrlTranslationInLanguage($current, $languages__key, $cur_url);
            if ($current === $languages__key && $this->host->shouldUseLangQueryArg()) {
                $trans_url = $this->host->appendArgToUrl($trans_url, 'lang', $current);
            }
            $hreflang = $this->settings->getHreflangCodeForLanguage($languages__key);
            $data[] = [
                'code' => $languages__key,
                'hreflang' => $hreflang,
                'label' => $languages__value,
                'url' => $trans_url,
                'active' => $current === $languages__key
            ];
        }
        return $data;
    }

    function getLanguagePickerHtml(
        $with_args = true,
        $cur_url = null,
        $hide_active = false,
        $parent_classes = 'lngpicker',
        $only_show_codes = false,
        $add_bem_classes = false,
        $child_classes = null
    ) {
        $data = $this->getLanguagePickerData($with_args, $cur_url, $hide_active);
        $html = '';
        $html .= '<ul class="' . $parent_classes . '">';
        $bem_class_prefix = null;
        if ($add_bem_classes === true) {
            $bem_class_prefix = explode(' ', $parent_classes)[0];
        }
        foreach ($data as $data__value) {
            $html .= '<li' . ($add_bem_classes ? ' class="' . $bem_class_prefix . '__item"' : '') . '>';
            $link_class = [];
            if ($data__value['active']) {
                $link_class[] = 'active';
            }
            if ($add_bem_classes === true) {
                $link_class[] = $bem_class_prefix . '__link';
                if ($data__value['active']) {
                    $link_class[] = $bem_class_prefix . '__link--active';
                }
            }
            if ($child_classes !== null) {
                $link_class[] = $child_classes;
            }
            $html .=
                '<a href="' .
                $data__value['url'] .
                '"' .
                (!empty($link_class) ? ' class="' . implode(' ', $link_class) . '"' : '') .
                ($only_show_codes === true ? ' title="' . $data__value['label'] . '"' : '') .
                '>';
            if ($only_show_codes === true) {
                $html .= mb_strtoupper($data__value['code']);
            } else {
                $html .= $data__value['label'];
            }
            $html .= '</a>';
            $html .= '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    function sourceLngIsCurrentLng()
    {
        if ($this->getCurrentLanguageCode() === $this->settings->getSourceLanguageCode()) {
            return true;
        }
        return false;
    }

    function sourceLngIsRefererLng()
    {
        if ($this->host->getRefererLanguageCode() === $this->settings->getSourceLanguageCode()) {
            return true;
        }
        return false;
    }

    function prepareTranslationAndAddDynamicallyIfNeeded(
        $orig,
        $lng_source,
        $lng_target,
        ?string $context = null,
        &$meta = []
    ) {
        $context = $this->autoDetermineContext($orig, $context);

        if (($context === 'slug' || $context === 'file') && $this->host->contentTranslationIsDisabledForUrl($orig)) {
            return null;
        }

        if ($lng_source === $lng_target) {
            if (
                $context === 'slug' &&
                $this->settings->getSourceLanguageCode() === $lng_source &&
                (($this->host->getPrefixForLanguageCode($lng_source) != '' &&
                    $this->host->getPrefixFromUrl($orig) != $this->host->getPrefixForLanguageCode($lng_source)) ||
                    $this->host->shouldUseLangQueryArg())
            ) {
                return $this->modifyLink($orig, $lng_source, $lng_target, $meta);
            }
            return null;
        }

        if ($context === 'slug') {
            $trans = $this->getTranslationOfLinkHrefAndAddDynamicallyIfNeeded($orig, $lng_source, $lng_target, $meta);
            if ($trans === null) {
                return $orig;
            }
            return $trans;
        }
        if ($context === 'file') {
            $trans = $this->getTranslationOfFileAndAddDynamicallyIfNeeded($orig, $lng_source, $lng_target, $meta);
            if ($trans === null) {
                return $orig;
            }
            return $trans;
        }
        if ($context === 'url') {
            $trans = $this->getTranslationOfUrlAndAddDynamicallyIfNeeded($orig, $lng_source, $lng_target, $meta);
            if ($trans === null) {
                return $orig;
            }
            return $trans;
        }
        if ($context === 'email') {
            $trans = $this->getTranslationOfEmailAndAddDynamicallyIfNeeded($orig, $lng_source, $lng_target, $meta);
            if ($trans === null) {
                return $orig;
            }
            return $trans;
        }
        if ($context === 'title' || $context === 'description') {
            $trans = $this->getTranslationOfTitleDescriptionAndAddDynamicallyIfNeeded(
                $orig,
                $lng_source,
                $lng_target,
                $context,
                $meta
            );
            if ($trans === null) {
                return $orig;
            }
            return $trans;
        }

        if ($this->stringShouldNotBeTranslated($orig, $context)) {
            return null;
        }
        return $this->getTranslationAndAddDynamicallyIfNeeded($orig, $lng_source, $lng_target, $context, $meta);
    }

    function getTranslationOfTitleDescriptionAndAddDynamicallyIfNeeded(
        $orig,
        $lng_source,
        $lng_target,
        $context,
        &$meta = []
    ) {
        $orig = str_replace(' ', ' ', $orig); // replace hidden &nbsp; chars
        $delimiters = ['//', '|', '·', '•', '>', '-', '–', '—', ':', '*', '⋆', '~', '«', '»', '<'];
        $delimiters_encoded = [];
        foreach ($delimiters as $delimiters__value) {
            $delimiters_encoded[] = htmlentities($delimiters__value);
        }
        $delimiters = array_merge($delimiters_encoded, $delimiters);
        foreach ($delimiters as $delimiters__value) {
            if (mb_strpos($orig, ' ' . $delimiters__value . ' ') !== false) {
                $orig_parts = explode(' ' . $delimiters__value . ' ', $orig);
                foreach ($orig_parts as $orig_parts__key => $orig_parts__value) {
                    if ($this->stringShouldNotBeTranslated($orig_parts__value, $context)) {
                        continue;
                    }
                    $trans = $this->getTranslationAndAddDynamicallyIfNeeded(
                        $orig_parts__value,
                        $lng_source,
                        $lng_target,
                        $context,
                        $meta
                    );
                    $orig_parts[$orig_parts__key] = $trans;
                }
                $trans = implode(' ' . $delimiters__value . ' ', $orig_parts);
                return $trans;
            }
        }
        return $this->getTranslationAndAddDynamicallyIfNeeded($orig, $lng_source, $lng_target, $context, $meta);
    }

    function modifyLink($link, $lng_source, $lng_target, &$meta = [])
    {
        return $this->modifyLinkAndGetTranslationOfLinkHrefAndAddDynamicallyIfNeeded(
            $link,
            $lng_source,
            $lng_target,
            false,
            $meta
        );
    }

    function getTranslationOfLinkHrefAndAddDynamicallyIfNeeded($link, $lng_source, $lng_target, &$meta = [])
    {
        return $this->modifyLinkAndGetTranslationOfLinkHrefAndAddDynamicallyIfNeeded(
            $link,
            $lng_source,
            $lng_target,
            true,
            $meta
        );
    }

    function modifyLinkAndGetTranslationOfLinkHrefAndAddDynamicallyIfNeeded(
        $link,
        $lng_source,
        $lng_target,
        $translate,
        &$meta = []
    ) {
        if ($link === null || trim($link) === '') {
            return $link;
        }
        if (mb_strpos(trim($link, '/'), '#') === 0) {
            return $link;
        }
        if (mb_strpos(trim($link, '/'), '&') === 0) {
            return $link;
        }
        if ($this->host->contentTranslationIsDisabledForUrl($link)) {
            return $link;
        }
        if ($this->host->urlIsStaticFile($link)) {
            return $link;
        }

        // append lang parameter
        if ($this->host->shouldUseLangQueryArg()) {
            $link = $this->host->appendArgToUrl($link, 'lang', $lng_target);
        }

        // append frontend editor parameter
        if ($this->settings->get('frontend_editor') === true) {
            $link = $this->host->appendArgToUrl($link, 'gtbabel_frontend_editor', '1');
        }

        if (mb_strpos(trim($link, '/'), '?') === 0) {
            return $link;
        }

        $is_absolute_link =
            mb_strpos($link, $this->host->getBaseUrlForLanguageCode($this->settings->getSourceLanguageCode())) === 0;
        if (mb_strpos($link, 'http') !== false && $is_absolute_link === false) {
            return $link;
        }
        if (mb_strpos($link, 'http') === false && mb_strpos($link, ':') !== false) {
            return $link;
        }

        // strip out host/lng
        $link = $this->host->getPathWithoutPrefixFromUrl($link);

        if ($translate === true) {
            if (!$this->host->slugTranslationIsDisabledForUrl($link)) {
                [$link, $link_arguments] = $this->urlQueryArgsStripAndTranslate($link, $lng_source, $lng_target, $meta);
                $url_parts = explode('/', $link);
                foreach ($url_parts as $url_parts__key => $url_parts__value) {
                    if (
                        $this->stringShouldNotBeTranslated($url_parts__value, 'slug') &&
                        ($this->data['cache'][$lng_source][$lng_target]['slug'][
                            $this->translationKey($url_parts__value, 'slug')
                        ] ??
                            '') ===
                            ''
                    ) {
                        continue;
                    }
                    $url_parts[$url_parts__key] = $this->getTranslationAndAddDynamicallyIfNeeded(
                        $url_parts__value,
                        $lng_source,
                        $lng_target,
                        'slug',
                        $meta
                    );
                }
                $link = implode('/', $url_parts);
                $link = $this->urlQueryArgsAppend($link, $link_arguments);
            }
        }
        if ($is_absolute_link === true) {
            $link = rtrim($this->host->getBaseUrlWithPrefixForLanguageCode($lng_target), '/') . '/' . ltrim($link, '/');
        } else {
            if ($this->host->getPrefixForLanguageCode($lng_target) != '') {
                $link =
                    (mb_strpos($link, '/') === 0 ? '/' : '') .
                    $this->host->getPrefixForLanguageCode($lng_target) .
                    '/' .
                    ltrim($link, '/');
            }
        }

        return $link;
    }

    function getTranslationOfFileAndAddDynamicallyIfNeeded($orig, $lng_source, $lng_target, &$meta = [])
    {
        $urls = $this->extractUrlsFromString($orig);
        foreach ($urls as $urls__value) {
            if (
                strpos($urls__value, 'http') !== 0 ||
                strpos($urls__value, $this->host->getBaseUrlForSourceLanguage()) !== false
            ) {
                // always submit relative urls
                $urls__value = $this->host->getPathWithoutPrefixFromUrl($urls__value);
                // trim first/last slash
                $urls__value = trim($urls__value, '/');
            }

            // skip external files (disabled!)
            /*
            if (
                strpos($urls__value, 'http') === 0 &&
                strpos($urls__value, $this->host->getBaseUrlForSourceLanguage()) === false
            ) {
                continue;
            }
            */
            if ($this->stringShouldNotBeTranslated($urls__value, 'file')) {
                continue;
            }

            // detect wordpress thumbnails and prevent adding multiple entries
            $thumbnail_data = [];
            if ($this->utils->isWordPress()) {
                if (function_exists('wp_get_registered_image_subsizes')) {
                    $thumbnail_sizes = wp_get_registered_image_subsizes();
                    if (!empty($thumbnail_sizes)) {
                        foreach ($thumbnail_sizes as $thumbanil_sizes__key => $thumbnail_sizes__value) {
                            foreach (
                                [
                                    '/.+(-' . $thumbnail_sizes__value['width'] . 'x[0-9]+)\.(jpg|png|gif)$/',
                                    '/.+(-[0-9]+x' . $thumbnail_sizes__value['height'] . ')\.(jpg|png|gif)$/'
                                ]
                                as $regex_patterns__value
                            ) {
                                if (preg_match($regex_patterns__value, $urls__value, $matches)) {
                                    if (!empty($matches) && isset($matches[1]) && isset($matches[2])) {
                                        $thumbnail_data['orig'] = $urls__value;
                                        $thumbnail_data['size'] = $thumbanil_sizes__key;
                                        $urls__value = str_replace($matches[1], '', $urls__value);
                                        break 2;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            $trans = $this->getExistingTranslationFromCache($urls__value, $lng_source, $lng_target, 'file', $meta);
            if ($trans === false) {
                $this->addTranslationToDatabaseAndToCache(
                    $urls__value,
                    $urls__value,
                    $lng_source,
                    $lng_target,
                    'file',
                    false,
                    $meta
                );
            } else {
                if (
                    $this->settings->get('unchecked_strings') === 'trans' ||
                    $this->stringIsChecked($urls__value, $lng_source, $lng_target, 'file')
                ) {
                    if ($this->utils->isWordPress()) {
                        if (!empty($thumbnail_data)) {
                            if (function_exists('attachment_url_to_postid')) {
                                $attachment_id = attachment_url_to_postid(
                                    $this->host->getBaseUrlForSourceLanguage() . '/' . $trans
                                );
                                if ($attachment_id > 0) {
                                    if (function_exists('get_the_post_thumbnail_url')) {
                                        $attachment_url = wp_get_attachment_image_url(
                                            $attachment_id,
                                            $thumbnail_data['size']
                                        );
                                        if ($attachment_url !== false) {
                                            $attachment_url = $this->host->getPathWithoutPrefixFromUrl($attachment_url);
                                            $attachment_url = trim($attachment_url, '/');
                                            $trans = $attachment_url;
                                            $urls__value = $thumbnail_data['orig'];
                                        }
                                    }
                                }
                            }
                        }
                    }
                    $orig = str_replace($urls__value, $trans, $orig);
                } elseif ($this->settings->get('unchecked_strings') === 'hide') {
                    $orig = str_replace($urls__value, '', $orig);
                }
            }
        }
        return $orig;
    }

    function getTranslationOfEmailAndAddDynamicallyIfNeeded($orig, $lng_source, $lng_target, &$meta = [])
    {
        $is_link = strpos($orig, 'mailto:') === 0;
        if ($is_link) {
            $orig = str_replace('mailto:', '', $orig);
        }
        // cut off args
        $args = null;
        $args_pos = strpos($orig, '?');
        if ($args_pos !== false) {
            $args = substr($orig, $args_pos + 1);
            $orig = substr($orig, 0, $args_pos);
            parse_str(htmlspecialchars_decode($args, ENT_QUOTES), $args_array);
            $args_array_trans = [];
            foreach ($args_array as $args_array__key => $args_array__value) {
                if ($this->stringShouldNotBeTranslated($args_array__value, null)) {
                    $args_array_trans[] = rawurlencode($args_array__key) . '=' . rawurlencode($args_array__value);
                    continue;
                }
                $args_array__value = $this->prepareTranslationAndAddDynamicallyIfNeeded(
                    $args_array__value,
                    $lng_source,
                    $lng_target,
                    null,
                    $meta
                );
                $args_array_trans[] = rawurlencode($args_array__key) . '=' . rawurlencode($args_array__value);
            }
            $args = '?' . implode('&', $args_array_trans);
        }
        if (trim($orig) != '') {
            $trans = $this->getExistingTranslationFromCache($orig, $lng_source, $lng_target, 'email', $meta);
            if ($trans === false) {
                $this->addTranslationToDatabaseAndToCache(
                    $orig,
                    $orig,
                    $lng_source,
                    $lng_target,
                    'email',
                    false,
                    $meta
                );
            } else {
                if (
                    $this->settings->get('unchecked_strings') === 'trans' ||
                    $this->stringIsChecked($orig, $lng_source, $lng_target, 'email')
                ) {
                    $trans = ($is_link ? 'mailto:' : '') . $trans;
                    $trans .= $args;
                    return $trans;
                } elseif ($this->settings->get('unchecked_strings') === 'hide') {
                    return '';
                }
            }
        }
        $orig = ($is_link ? 'mailto:' : '') . $orig;
        $orig .= $args;
        return $orig;
    }

    function getTranslationOfUrlAndAddDynamicallyIfNeeded($orig, $lng_source, $lng_target, &$meta = [])
    {
        $trans = $this->getExistingTranslationFromCache($orig, $lng_source, $lng_target, 'url', $meta);
        if ($trans === false) {
            $this->addTranslationToDatabaseAndToCache($orig, $orig, $lng_source, $lng_target, 'url', false, $meta);
        } else {
            if (
                $this->settings->get('unchecked_strings') === 'trans' ||
                $this->stringIsChecked($orig, $lng_source, $lng_target, 'url')
            ) {
                return $trans;
            } elseif ($this->settings->get('unchecked_strings') === 'hide') {
                return '';
            }
        }
        return $orig;
    }

    function extractUrlsFromString($str)
    {
        $urls = [];
        // extract urls from style tag
        if (strpos($str, 'url(') !== false) {
            preg_match_all('/url\((.+?)\)/', $str, $matches);
            foreach ($matches[1] as $matches__value) {
                $matches__value = htmlspecialchars_decode($matches__value, ENT_QUOTES);
                $urls[] = trim(trim(trim(trim($matches__value), '\''), '"'));
            }
        }
        // extract urls from srcset
        elseif (strpos($str, ',') !== false) {
            $urls = explode(',', $str);
            foreach ($urls as $urls__key => $urls__value) {
                $urls[$urls__key] = trim(explode(' ', trim($urls__value))[0]);
            }
        } else {
            $urls[] = $str;
        }
        return $urls;
    }

    function getTranslationAndAddDynamicallyIfNeeded(
        $orig,
        $lng_source,
        $lng_target,
        ?string $context = null,
        &$meta = []
    ) {
        /*
        $orig
        - <a href="https://tld.com" class="foo" data-bar="baz">Hallo</a> Welt!
        - Das deutsche <a href="https://1.com">Brot</a> <a href="https://2.com">vermisse</a> ich am meisten.
        - Das deutsche <strong>Brot</strong> <a href="https://1.com">vermisse</a> ich am meisten.
        - <a class="notranslate foo">Hallo</a> Welt!
        - Das ist ein Link https://tld.com im Text.
        - <span class="logo"></span> Hallo Welt.

        $origWithoutPrefixSuffix
        - <a href="https://tld.com" class="foo" data-bar="baz">Hallo</a> Welt!
        - Das deutsche <a href="https://1.com">Brot</a> <a href="https://2.com">vermisse</a> ich am meisten.
        - Das deutsche <strong>Brot</strong> <a href="https://1.com">vermisse</a> ich am meisten.
        - <a class="notranslate foo">Hallo</a> Welt!
        - Das ist ein Link https://tld.com im Text.
        - Hallo Welt.

        $origWithoutPrefixSuffixWithoutAttributes
        - <a>Hallo</a> Welt!
        - Das deutsche <a>Brot</a> <a>vermisse</a> ich am meisten.
        - Das deutsche <strong>Brot</strong> <a>vermisse</a> ich am meisten.
        - <a class="notranslate">Hallo</a> Welt!
        - Das ist ein Link https://tld.com im Text.
        - Hallo Welt.

        $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks
        - <a>Hallo</a> Welt!
        - Das deutsche <a>Brot</a> <a>vermisse</a> ich am meisten.
        - Das deutsche <strong>Brot</strong> <a>vermisse</a> ich am meisten.
        - <a class="notranslate">Hallo</a> Welt!
        - Das ist ein Link {1} im Text.
        - Hallo Welt.

        $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinksWithIds
        - <a p="1">Hallo</a> Welt!
        - Das deutsche <a p="1">Brot</a> <a p="2">vermisse</a> ich am meisten.
        - Das deutsche <strong p="1">Brot</strong> <a p="1">vermisse</a> ich am meisten.
        - <a class="notranslate" p="1">Hallo</a> Welt!
        - Das ist ein Link {1} im Text.
        - Hallo Welt.

        $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinksWithIds
        - <a p="1">Hello</a> world!
        - I <a p="2">miss</a> German <a p="1">bread</a> the most.
        - I <a p="1">miss</a> German <strong p="1">bread</strong> the most.
        - <a class="notranslate" p="1">Hallo</a> world!
        - This is a link {1} in the text
        - Hallo Welt.

        $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks
        - <a>Hello</a> world!
        - I <a p="2">miss</a> German <a p="1">bread</a> the most.
        - I <a>miss</a> German <strong>bread</strong> the most.
        - <a class="notranslate">Hallo</a> world!
        - This is a link {1} in the text
        - Hello world.

        $transWithoutPrefixSuffixWithoutInlineLinks
        - <a href="https://tld.com" class="foo" data-bar="baz">Hello</a> world!
        - I <a href="https://2.com">miss</a> German <a href="https://1.com">bread</a> the most.
        - I <a href="https://1.com">miss</a> German <strong>bread</strong> the most.
        - <a class="notranslate foo">Hallo</a> world!
        - This is a link {1} in the text
        - Hello world.

        $transWithoutPrefixSuffix
        - <a href="https://tld.com" class="foo" data-bar="baz">Hello</a> world!
        - I <a href="https://2.com">miss</a> German <a href="https://1.com">bread</a> the most.
        - I <a href="https://1.com">miss</a> German <a href="strong>bread</strong> the most.
        - <a class="notranslate foo">Hallo</a> world!
        - This is a link https://tld.com/en/ in the text
        - Hello world.

        $trans
        - <a href="https://tld.com" class="foo" data-bar="baz">Hello</a> world!
        - I <a href="https://2.com">miss</a> German <a href="https://1.com">bread</a> the most.
        - I <a href="https://1.com">miss</a> German <strong>bread</strong> the most.
        - <a class="notranslate foo">Hallo</a> world!
        - This is a link https://tld.com/en/ in the text
        - <span class="logo"></span> Hello world.
        */

        if ($context === 'slug') {
            $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks = $orig;
            $mappingTablePrefixSuffix = ['prefix' => '', 'suffix' => ''];
            $mappingTableTags = $mappingTableInlineLinks = $mappingTableStopwords = [];
        } else {
            [$origWithoutPrefixSuffix, $mappingTablePrefixSuffix] = $this->tags->removePrefixSuffix($orig);

            [$origWithoutPrefixSuffixWithoutAttributes, $mappingTableTags] = $this->tags->removeAttributes(
                $origWithoutPrefixSuffix
            );

            [
                $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks,
                $mappingTableInlineLinks,
                $mappingTableStopwords
            ] = $this->tags->removeInlineLinksAndStopwords($origWithoutPrefixSuffixWithoutAttributes);

            $mappingTableInlineLinks = $this->translateInlineLinks($mappingTableInlineLinks, $meta);
        }

        // if string consists only of placeholders
        if (preg_match('/^(( )*({\d+})( )*)+$/', $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks)) {
            $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks = $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks;
        } else {
            $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks = $this->getExistingTranslationFromCache(
                $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks,
                $lng_source,
                $lng_target,
                $context,
                $meta
            );

            if ($transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks === false) {
                $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinksWithIds = $this->tags->addIds(
                    $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks
                );
                $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinksWithIds = $this->autoTranslateString(
                    $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinksWithIds,
                    $lng_source,
                    $lng_target,
                    $context
                );
                if ($transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinksWithIds !== null) {
                    $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks = $this->tags->removeAttributesExceptIrregularIds(
                        $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinksWithIds
                    );
                    $this->addTranslationToDatabaseAndToCache(
                        $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks,
                        $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks,
                        $lng_source,
                        $lng_target,
                        $context,
                        true,
                        $meta
                    );
                } else {
                    $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks = $this->tags->removeAttributesExceptIrregularIds(
                        $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinksWithIds
                    );
                }
            }
        }

        $transWithoutPrefixSuffixWithoutInlineLinks = $this->tags->addAttributesAndRemoveIds(
            $transWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks,
            $mappingTableTags
        );

        $transWithoutPrefixSuffix = $this->tags->addInlineLinksAndStopwords(
            $transWithoutPrefixSuffixWithoutInlineLinks,
            $mappingTableInlineLinks,
            $mappingTableStopwords
        );

        $trans = $this->tags->addPrefixSuffix($transWithoutPrefixSuffix, $mappingTablePrefixSuffix);

        if (
            $this->settings->get('unchecked_strings') === 'trans' ||
            $this->stringIsChecked(
                $origWithoutPrefixSuffixWithoutAttributesWithoutInlineLinks,
                $lng_source,
                $lng_target,
                $context
            )
        ) {
            return $trans;
        } elseif ($this->settings->get('unchecked_strings') === 'hide') {
            return '';
        }
        return $orig;
    }

    function translateMissing()
    {
        $translations = $this->getGroupedTranslationsFromDatabase()['data'];
        foreach ($translations as $translations__value) {
            foreach ($this->settings->getSelectedLanguageCodes() as $languages__value) {
                if (isset($translations__value[$languages__value]) && $translations__value[$languages__value] != '') {
                    continue;
                }
                $auto_translate = in_array($translations__value['context'], ['', 'slug', 'title', 'description']);
                if ($auto_translate === true) {
                    $trans = $this->autoTranslateString(
                        $this->tags->addIds($translations__value[$translations__value['lng_source']]),
                        $translations__value['lng_source'],
                        $languages__value,
                        $translations__value['context']
                    );
                } else {
                    $trans = $translations__value[$translations__value['lng_source']];
                }
                if ($trans !== null) {
                    $this->addTranslationToDatabaseAndToCache(
                        $translations__value[$translations__value['lng_source']],
                        $this->tags->removeAttributesExceptIrregularIds($trans),
                        $translations__value['lng_source'],
                        $languages__value,
                        $translations__value['context'],
                        $auto_translate
                    );
                }
            }
        }
        $this->saveCacheToDatabase(false);
    }

    function autoTranslateString($orig, $lng_source, $lng_target, ?string $context = null)
    {
        if ($lng_source === null) {
            $lng_source = $this->settings->getSourceLanguageCode();
        }

        $trans = null;

        $service = $this->settings->getAutoTranslationService($lng_target);

        if ($this->settings->get('auto_translation') === true) {
            // determine lng codes
            $lng_source_service = $this->settings->getApiLngCodeForService($service, $lng_source);
            $lng_target_service = $this->settings->getApiLngCodeForService($service, $lng_target);
            if ($lng_source_service === null || $lng_target_service === null) {
                return null;
            }

            // check for throttling
            if ($this->statsThrottlingIsActive($service)) {
                return null;
            }

            // obtain (random) api key
            $api_key = null;
            $service_data = $this->settings->getAutoTranslationServiceData($service);
            if (@$service_data['api_keys'] != '') {
                if (is_array($service_data['api_keys'])) {
                    $api_key = $service_data['api_keys'][array_rand($service_data['api_keys'])];
                } else {
                    $api_key = $service_data['api_keys'];
                }
            }

            if (in_array($service, ['google', 'microsoft', 'deepl'])) {
                if ($service === 'google') {
                    if ($api_key == '') {
                        return null;
                    }
                    $trans = null;
                    // sometimes google translation api has some hickups (especially in latin); we overcome this by trying it again
                    $tries = 0;
                    while ($tries < 10) {
                        try {
                            $trans = __::translate_google($orig, $lng_source_service, $lng_target_service, $api_key);
                            //$this->log->generalLog(['SUCCESSFUL TRANSLATION', $orig, $lng_source, $lng_target, $api_key, $trans]);
                            break;
                        } catch (\Throwable $t) {
                            //$this->log->generalLog(['FAILED TRANSLATION (TRIES: ' . $tries . ')',$t->getMessage(),$orig,$lng_source,$lng_target,$api_key,$trans]);
                            if (strpos($t->getMessage(), 'PERMISSION_DENIED') !== false) {
                                break;
                            }
                            sleep(1);
                            $tries++;
                        }
                    }
                    if ($trans === null || $trans === '') {
                        return null;
                    }
                }

                if ($service === 'microsoft') {
                    if ($api_key == '') {
                        return null;
                    }
                    try {
                        $trans = __::translate_microsoft($orig, $lng_source_service, $lng_target_service, $api_key);
                    } catch (\Throwable $t) {
                        $trans = null;
                    }
                    if ($trans === null || $trans === '') {
                        return null;
                    }
                }

                if ($service === 'deepl') {
                    if ($api_key == '') {
                        return null;
                    }
                    try {
                        $trans = __::translate_deepl($orig, $lng_source_service, $lng_target_service, $api_key);
                    } catch (\Throwable $t) {
                        $trans = null;
                    }
                    if ($trans === null || $trans === '') {
                        return null;
                    }
                }
            } else {
                try {
                    $api_url = null;
                    if (@$service_data['api_url'] != '') {
                        $api_url = $service_data['api_url'];
                    }
                    if ($api_url == '') {
                        return null;
                    }
                    $api_url = str_replace('&amp;', '&', $api_url);
                    $api_url = str_replace('%str%', urlencode($orig), $api_url);
                    $api_url = str_replace('%lng_source%', $lng_source, $api_url);
                    $api_url = str_replace('%lng_target%', $lng_target, $api_url);
                    if ($api_key != '') {
                        $api_url = str_replace('%api_key%', $api_key, $api_url);
                    }
                    $response = __::curl($api_url);
                    if (
                        empty($response) ||
                        !isset($response->result) ||
                        empty($response->result) ||
                        !isset($response->result->data) ||
                        empty($response->result->data) ||
                        !isset($response->result->data->trans) ||
                        $response->result->data->trans == ''
                    ) {
                        return null;
                    }
                    $trans = $response->result->data->trans;
                } catch (\Throwable $t) {
                    $trans = null;
                }
                if ($trans === null || $trans === '') {
                    return null;
                }
            }

            // increase stats
            $this->statsIncreaseCharLengthForService($service, mb_strlen($orig));

            if ($context === 'slug') {
                $trans = $this->utils->slugify($trans, $orig, $lng_target);
            }
        } else {
            $trans = $this->translateStringMock($orig, $lng_source, $lng_target, $context);
        }

        // slug collission detection
        if ($context === 'slug') {
            $counter = 2;
            while (
                $trans !== '' &&
                $trans !== null &&
                isset(
                    $this->data['cache_reverse'][$lng_source][$lng_target][$context][
                        $this->translationKey($trans, $context)
                    ]
                )
            ) {
                if ($counter > 2) {
                    $trans = mb_substr($trans, 0, mb_strrpos($trans, '-'));
                }
                $trans .= '-' . $counter;
                $counter++;
            }
        }

        if ($this->settings->get('debug_translations') === true) {
            if ($context !== 'slug' && $context !== 'url') {
                $trans = '%|%' . $trans . '%|%';
            }
        }

        if ($trans === '') {
            return null;
        }

        return $trans;
    }

    function removeLineBreaksAndPrepareString($orig)
    {
        $str = $orig;
        $str = __::trim_whitespace($str);
        $str = str_replace(['&#13;', "\r"], '', $str); // replace nasty carriage returns \r
        $str = preg_replace('/[\t]+/', ' ', $str); // replace multiple tab spaces with one tab space
        $parts = explode(PHP_EOL, $str);
        foreach ($parts as $parts__key => $parts__value) {
            $parts__value = __::trim_whitespace($parts__value);
            if ($parts__value == '') {
                unset($parts[$parts__key]);
            } else {
                $parts[$parts__key] = $parts__value;
            }
        }
        $str = implode(' ', $parts);
        return $str;
    }

    function reintroduceOuterLineBreaks($str, $orig_withoutlb, $orig_with_lb)
    {
        $pos_lb_begin = 0;
        while (mb_substr($orig_with_lb, $pos_lb_begin, 1) !== mb_substr($orig_withoutlb, 0, 1)) {
            $pos_lb_begin++;
        }
        $pos_lb_end = mb_strlen($orig_with_lb) - 1;
        while (
            mb_substr($orig_with_lb, $pos_lb_end, 1) !== mb_substr($orig_withoutlb, mb_strlen($orig_withoutlb) - 1, 1)
        ) {
            $pos_lb_end--;
        }
        $str = mb_substr($orig_with_lb, 0, $pos_lb_begin) . $str . mb_substr($orig_with_lb, $pos_lb_end + 1);
        return $str;
    }

    function translateStringMock($str, $lng_source, $lng_target, ?string $context = null)
    {
        if ($lng_source === null) {
            $lng_source = $this->settings->getSourceLanguageCode();
        }
        if ($context === 'slug' || $context === 'url') {
            $pos = mb_strlen($str) - mb_strlen('-' . $lng_source);
            if (mb_strrpos($str, '-' . $lng_source) === $pos) {
                $str = mb_substr($str, 0, $pos);
            }
            if ($lng_target === $lng_source) {
                return $str;
            }
            return $str . ($context != '' ? '-' . $context : '') . '-' . $lng_target;
        }
        return $str . ($context != '' ? '-' . $context : '') . '-' . $lng_target;
    }

    function stringShouldNotBeTranslated($str, ?string $context = null)
    {
        if ($str === null || $str === true || $str === false || $str === '') {
            return true;
        }
        $str = trim($str, ' \'"');
        if ($str == '') {
            return true;
        }
        $length = mb_strlen($str);
        // numbers
        if (is_numeric($str)) {
            return true;
        }
        // if the string does not contain any char of a string of ANY language
        // see https://stackoverflow.com/a/48902765/2068362
        if (preg_match('/\p{L}/u', $str) !== 1) {
            return true;
        }
        if (preg_match('/^[a-z](\)|\])$/', $str)) {
            return true;
        }
        // lng codes
        if ($context === 'slug') {
            $lngs = $this->settings->getSelectedLanguageCodes();
            if ($lngs !== null) {
                if (in_array(strtolower($str), $lngs)) {
                    return true;
                }
            }
        }
        if ($context === 'slug') {
            if (mb_strpos(trim($str, '/'), '#') === 0) {
                return true;
            }
            if (mb_strpos(trim($str, '/'), '?') === 0) {
                return true;
            }
            if (mb_strpos(trim($str, '/'), '&') === 0) {
                return true;
            }
            // static files like big-image.jpg
            if (preg_match('/.+\.[a-zA-Z\d]+$/', $str)) {
                return true;
            }
        }
        // detect paths to php scripts
        if (mb_strpos($str, ' ') === false && mb_strpos($str, '.php') !== false) {
            return true;
        }
        // parse errors
        if (mb_stripos($str, 'parse error') !== false || mb_stripos($str, 'syntax error') !== false) {
            return true;
        }
        // detect print_r outputs
        if (mb_strpos($str, '(') === 0 && mb_strrpos($str, ')') === $length - 1 && mb_strpos($str, '=') !== false) {
            return true;
        }
        if (mb_strpos($str, 'Array (') !== false || mb_strpos($str, '] =>') !== false) {
            return true;
        }
        // detect mathjax/latex
        if (mb_strpos($str, '$$') === 0 && mb_strrpos($str, '$$') === $length - 2) {
            return true;
        }
        if (mb_strpos($str, '\\(') === 0 && mb_strrpos($str, '\\)') === $length - 2) {
            return true;
        }
        // (multiple) classes
        if (preg_match('/^(\.)[a-z][a-z0-9- \.]*$/', $str)) {
            return true;
        }
        if ($context !== 'email' && $context !== 'slug' && $context !== 'file' && $context !== 'url') {
            // don't ignore root relative links beginning with "/"
            if (strpos($str, ' ') === false && strpos($str, '/') === false) {
                if (strpos($str, '_') !== false) {
                    return true;
                }
                if (strpos($str, '--') !== false) {
                    return true;
                }
                if (preg_match('/[0-9]+[A-Z]+/', $str)) {
                    return true;
                }
                if (preg_match('/[A-Z]+[0-9]+/', $str)) {
                    return true;
                }
            }
        }
        return false;
    }

    function autoDetermineContext($value, ?string $suggestion = null)
    {
        $context = $suggestion;
        if ($context === null || $context == '') {
            if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $context = 'email';
            } elseif (mb_strpos($value, $this->host->getBaseUrlForSourceLanguage()) === 0) {
                // absolute internal links
                $context = 'slug|file|url';
            } elseif (
                // values beginning with external http
                mb_strpos($value, 'http') === 0 &&
                mb_strpos($value, ' ') === false
            ) {
                $context = 'url';
            } elseif (preg_match('/^[a-z-\/]+(\.[a-z]{1,4})$/', $value)) {
                // foo.html
                $context = 'slug|file|url';
            } elseif (preg_match('/^\/[a-z-_\/\.]+$/', $value)) {
                // /foo/bar
                $context = 'slug|file|url';
            }
        }
        if ($context === 'slug|file|url') {
            $value_to_check_for_file = $value;
            $value_to_check_for_file = trim($value_to_check_for_file);
            // if no protocol/domain is provided
            if (!preg_match('/^[a-zA-Z]+?:.+$/', $value_to_check_for_file)) {
                $value_to_check_for_file = $this->host->getBaseUrlForSourceLanguage() . '/' . $value_to_check_for_file;
            }
            // .php/.html are considered non static
            $value_to_check_for_file = str_replace(['.php', '.html'], '', $value_to_check_for_file);
            // strip away args
            if (mb_strpos($value_to_check_for_file, '?') !== false) {
                $value_to_check_for_file = mb_substr(
                    $value_to_check_for_file,
                    0,
                    mb_strpos($value_to_check_for_file, '?')
                );
            }

            $value_to_check_for_file = str_replace('://', '', $value_to_check_for_file);
            if (
                preg_match(
                    '/\/.+\.(3g2|3gp|7z|aac|abw|arc|avi|azw|bin|bmp|bz|bz2|csh|css|csv|doc|docx|eot|epub|gif|gz|htm|html|ico|ics|jar|jpeg|jpg|js|json|jsonld|mid|midi|mjs|mp3|mpeg|mpkg|odp|ods|odt|oga|ogv|ogx|opus|otf|pdf|php|png|ppt|pptx|rar|rtf|sh|svg|swf|tar|tif|tiff|ts|ttf|txt|vsd|wav|weba|webm|webp|woff|woff2|xhtml|xls|xlsx|xml|xul|zip)$/',
                    $value_to_check_for_file
                )
            ) {
                return 'file';
            }

            if (
                preg_match('/^[a-zA-Z]+?:.+$/', $value) &&
                mb_strpos($value, $this->host->getBaseUrlForSourceLanguage()) !== 0
            ) {
                return 'url';
            }

            return 'slug';
        }
        return $context;
    }

    function stringIsChecked($str, $lng_source, $lng_target, ?string $context = null)
    {
        if ($lng_target === $lng_source) {
            return true;
        }
        if ($str === '' || $str === null) {
            return false;
        }
        return ($this->data['checked_strings'][$lng_source][$lng_target][$context ?? ''][
            $this->translationKey((string) $str, $context)
        ] ??
            false) ==
            '1';
    }

    function getUrlTranslationInLanguage($from_lng, $to_lng, ?string $url = null)
    {
        if ($url === null) {
            $url = $this->host->getCurrentUrlWithArgs();
        }
        if ($this->host->contentTranslationIsDisabledForUrl($url)) {
            return $url;
        }
        if ($this->host->urlIsStaticFile($url)) {
            return $url;
        }
        $path = $this->host->getPathWithoutPrefixFromUrl($url);
        $path =
            $this->host->getBaseUrlWithPrefixForLanguageCode($to_lng) .
            '/' .
            ltrim($this->getPathTranslationInLanguage($from_lng, $to_lng, $path), '/');
        if (strpbrk($path, '?#') === false) {
            $path = rtrim($path, '/') . (str_ends_with($url, '/') ? '/' : '');
        }
        return $path;
    }

    function getTranslationInForeignLng($str, $to_lng, $from_lng = null, $context = null)
    {
        $data = [
            'trans' => false,
            'str_in_lng_source' => false,
            'checked_from' => true,
            'checked_to' => true
        ];
        if ($from_lng === $this->settings->getSourceLanguageCode()) {
            $data['str_in_lng_source'] = $str;
        } else {
            $data['str_in_lng_source'] = $this->getExistingTranslationReverseFromCache(
                $str,
                $this->settings->getSourceLanguageCode(),
                $from_lng,
                $context
            );
        }
        if ($data['str_in_lng_source'] === false) {
            return $data;
        }
        if (
            $to_lng === $this->settings->getSourceLanguageCode() ||
            ($this->stringShouldNotBeTranslated($data['str_in_lng_source'], $context) &&
                ($context !== 'slug' ||
                    ($this->data['cache'][$this->settings->getSourceLanguageCode()][$to_lng]['slug'][
                        $this->translationKey($data['str_in_lng_source'], 'slug')
                    ] ??
                        '') ===
                        ''))
        ) {
            $data['trans'] = $data['str_in_lng_source'];
            return $data;
        }
        $data['checked_from'] =
            $this->settings->get('unchecked_strings') === 'trans' ||
            $this->stringIsChecked(
                $data['str_in_lng_source'],
                $this->settings->getSourceLanguageCode(),
                $from_lng,
                $context
            );
        $data['checked_to'] =
            $this->settings->get('unchecked_strings') === 'trans' ||
            $this->stringIsChecked(
                $data['str_in_lng_source'],
                $this->settings->getSourceLanguageCode(),
                $to_lng,
                $context
            );
        $data['trans'] = $this->getExistingTranslationFromCache(
            $data['str_in_lng_source'],
            $this->settings->getSourceLanguageCode(),
            $to_lng,
            $context
        );
        return $data;
    }

    function getTranslationInForeignLngAndAddDynamicallyIfNeeded(
        $str,
        $lng_target = null,
        $lng_source = null,
        $context = null
    ) {
        if ($lng_target === null) {
            $lng_target = $this->getCurrentLanguageCode();
        }
        if ($lng_source === null) {
            $lng_source = $this->settings->getSourceLanguageCode();
        }
        $data = $this->getTranslationInForeignLng($str, $lng_target, $lng_source, $context);
        $trans = $data['trans'];
        if ($trans === false) {
            if ($lng_source === $this->settings->getSourceLanguageCode()) {
                $str_in_source = $str;
            } else {
                $str_in_source = $this->autoTranslateString(
                    $str,
                    $lng_source,
                    $this->settings->getSourceLanguageCode(),
                    $context
                );
                $this->addTranslationToDatabaseAndToCache(
                    $str_in_source,
                    $str,
                    $this->settings->getSourceLanguageCode(),
                    $lng_source,
                    $context,
                    true
                );
            }
            $trans = $this->autoTranslateString(
                $str_in_source,
                $this->settings->getSourceLanguageCode(),
                $lng_target,
                $context
            );
            if ($trans !== null) {
                $this->addTranslationToDatabaseAndToCache(
                    $str_in_source,
                    $trans,
                    $this->settings->getSourceLanguageCode(),
                    $lng_target,
                    $context,
                    true
                );
            } else {
                $trans = $str;
            }
        }
        if ($data['checked_from'] === false || $data['checked_to'] === false) {
            return $str;
        }
        return $trans;
    }

    function getPathTranslationInLanguage($from_lng, $to_lng, $path = null, &$missing_translations = false)
    {
        /* this is a different approach than modifyLinkAndGetTranslationOfLinkHrefAndAddDynamicallyIfNeeded:
        if does not translate actively a link (which is generally in the source language)
        but tries to convert an already translated link to its source language (or any other language)
        this approach is mainly used in the router */
        if ($path == '') {
            return $path;
        }
        $sourceLanguage = $this->settings->getSourceLanguageCode();
        if ($from_lng === $to_lng && $from_lng === $sourceLanguage) {
            return $path;
        }
        if ($this->host->slugTranslationIsDisabledForUrl($path)) {
            return $path;
        }
        if ($this->host->urlIsStaticFile($path)) {
            return $path;
        }

        if ($from_lng === $to_lng) {
            $length = strcspn($path, '?#');
            $parts = explode('/', substr($path, 0, $length));
            foreach ($parts as $key => $part) {
                if ($part === '') {
                    continue;
                }
                $source = $this->getExistingTranslationReverseFromCache($part, $sourceLanguage, $from_lng, 'slug');
                if ($source !== false) {
                    $parts[$key] = $this->getTranslationAndAddDynamicallyIfNeeded(
                        $source,
                        $sourceLanguage,
                        $to_lng,
                        'slug'
                    );
                }
            }
            return implode('/', $parts) . substr($path, $length);
        }

        // append lang parameter
        if ($this->host->shouldUseLangQueryArg()) {
            $path = $this->host->appendArgToUrl($path, 'lang', $to_lng);
        }

        // append frontend editor parameter
        if ($this->settings->get('frontend_editor') === true) {
            $path = $this->host->appendArgToUrl($path, 'gtbabel_frontend_editor', '1');
        }

        [$path, $link_arguments] = $this->urlQueryArgsStripAndTranslate($path, $from_lng, $to_lng);

        $path_parts = explode('/', $path);

        foreach ($path_parts as $path_parts__key => $path_parts__value) {
            if ($path_parts[$path_parts__key] == '') {
                unset($path_parts[$path_parts__key]);
            }
        }
        $path_parts = array_values($path_parts);

        foreach ($path_parts as $path_parts__key => $path_parts__value) {
            $data = $this->getTranslationInForeignLng($path_parts__value, $to_lng, $from_lng, 'slug');
            if ($this->settings->get('unchecked_strings') !== 'trans') {
                // no string has been found in general (unchecked or checked)
                // this is always the case, if you are on a unchecked url (like /en/impressum)
                // and try to translate that e.g. from english to french and french is checked
                // redo the translation (and try to translate it not from the current language to the target language
                // but from the source language to the target language)
                if ($data['trans'] === false) {
                    $data = $this->getTranslationInForeignLng(
                        $path_parts__value,
                        $to_lng,
                        $this->settings->getSourceLanguageCode(),
                        'slug'
                    );
                }
                if ($data['checked_from'] === false && $data['checked_to'] === false) {
                    $trans = false;
                } elseif ($data['checked_from'] === true && $data['checked_to'] === false) {
                    $trans = $data['str_in_lng_source'];
                } elseif ($data['checked_from'] === false && $data['checked_to'] === true) {
                    $trans = false;
                } elseif ($data['checked_from'] === true && $data['checked_to'] === true) {
                    $trans = $data['trans'];
                }
            } else {
                $trans = $data['trans'];
            }
            if ($trans !== false) {
                $path_parts[$path_parts__key] = $trans;
            }

            // register, that in this slug (some) translations have been missing
            if ($trans === false && !$this->stringShouldNotBeTranslated($path_parts__value, 'slug')) {
                $missing_translations = true;
            }
        }

        $path = implode('/', $path_parts) . '/';

        $path = $this->urlQueryArgsAppend($path, $link_arguments);

        return $path;
    }

    function addCurrentUrlToTranslations($force = false)
    {
        if ($this->host->currentUrlIsStaticFile()) {
            return;
        }
        if (!$this->sourceLngIsCurrentLng()) {
            return;
        }
        if ($this->host->isAjaxRequest()) {
            return;
        }
        if ($this->host->slugTranslationIsDisabledForCurrentUrl()) {
            return;
        }
        /* on wp environments, this triggers also on 404s because it is too early called */
        /* we therefore stop here and trigger it later manually */
        if ($force === false && $this->utils->isWordPress()) {
            return;
        }
        if (!$this->host->responseCodeIsSuccessful()) {
            return;
        }
        // as we've seen, on wp we trigger later, so that also the post can be read
        $prevent_lngs = null;
        if ($this->utils->isWordPress()) {
            global $post;
            $prevent_lngs = get_post_meta($post->ID, 'gtbabel_prevent_lngs', true);
        }
        foreach ($this->settings->getSelectedLanguageCodesWithoutSource() as $languages__value) {
            if ($prevent_lngs != '' && in_array($languages__value, explode(',', $prevent_lngs))) {
                continue;
            }
            $this->prepareTranslationAndAddDynamicallyIfNeeded(
                $this->host->getCurrentUrl(),
                $this->settings->getSourceLanguageCode(),
                $languages__value,
                'slug'
            );
        }
    }

    function urlQueryArgsStripAndTranslate($link, $lng_source, $lng_target, &$meta = [])
    {
        $link_rules = $this->settings->get('url_query_args');
        if ($link_rules === null || empty($link_rules)) {
            $link_rules = ['type' => 'keep', 'selector' => '*'];
        }
        $link_arguments = [];
        foreach (['#', '?'] as $delimiter__value) {
            if (mb_strpos($link, $delimiter__value) !== false) {
                $link_arguments_before = mb_substr($link, mb_strpos($link, $delimiter__value));
                $link_arguments_after = $link_arguments_before;
                if ($delimiter__value === '?') {
                    $link_arguments_query = [];
                    $link_arguments_parts = parse_url($link_arguments_before);
                    parse_str(html_entity_decode($link_arguments_parts['query']), $link_arguments_query);
                    foreach ($link_arguments_query as $link_arguments_query__key => $link_arguments_query__value) {
                        if ($link_arguments_query__key === 'lang') {
                            $link_arguments_query[$link_arguments_query__key] = $lng_target;
                        } else {
                            $should_keep = true;
                            $should_translate = false;
                            $should_discard = false;
                            foreach ($link_rules as $link_rules__value) {
                                if (
                                    $link_rules__value['selector'] === '*' ||
                                    $link_rules__value['selector'] === $link_arguments_query__key
                                ) {
                                    ${'should_' . $link_rules__value['type']} = true;
                                }
                            }
                            if ($should_keep === false || $should_discard === true) {
                                unset($link_arguments_query[$link_arguments_query__key]);
                                continue;
                            }
                            if ($should_translate === true) {
                                if (
                                    $this->stringShouldNotBeTranslated(
                                        $link_arguments_query[$link_arguments_query__key],
                                        null
                                    )
                                ) {
                                    continue;
                                }
                                $link_arguments_query[
                                    $link_arguments_query__key
                                ] = $this->getTranslationAndAddDynamicallyIfNeeded(
                                    $link_arguments_query[$link_arguments_query__key],
                                    $lng_source,
                                    $lng_target,
                                    null,
                                    $meta
                                );
                            }
                        }
                    }
                    $link_arguments_after = '?' . http_build_query($link_arguments_query, '', '&');
                }
                $link_arguments[$delimiter__value] = [
                    'before' => $link_arguments_before,
                    'after' => $link_arguments_after
                ];
                $link = mb_substr($link, 0, mb_strpos($link, $delimiter__value));
            }
        }
        return [$link, $link_arguments];
    }

    function urlQueryArgsAppend($link, $link_arguments)
    {
        foreach (['?', '#'] as $delimiter__value) {
            if (array_key_exists($delimiter__value, $link_arguments)) {
                $link .= $link_arguments[$delimiter__value]['after'];
            }
        }
        return $link;
    }

    function statsGetTranslatedCharsByService($since = null)
    {
        $data = [];
        // sometimes the db does not yet exist
        try {
            $args = [];
            if ($since !== null) {
                $args[] = $since;
            }
            $data_raw = $this->db->fetch_all(
                'SELECT translated_by, SUM(' .
                    ($this->db->connect->engine === 'sqlite' ? 'LENGTH' : 'CHAR_LENGTH') .
                    '(str)) as length FROM ' .
                    $this->table .
                    ' WHERE translated_by IS NOT NULL' .
                    ($since !== null ? ' AND added > ?' : '') .
                    ' GROUP BY translated_by',
                $args
            );
            if (!empty($data_raw)) {
                foreach ($data_raw as $data_raw__value) {
                    $data[] = [
                        'service' => $data_raw__value['translated_by'],
                        'label' => $this->statsGetLabelForService($data_raw__value['translated_by']),
                        'length' => intval($data_raw__value['length']),
                        'costs' => $this->statsGetCosts($data_raw__value['translated_by'], $data_raw__value['length'])
                    ];
                }
            }
        } catch (\Exception $e) {
        }
        return $data;
    }

    function statsGetTranslatedCharsByServiceCompact($since = null)
    {
        $data = [];
        $services = $this->statsGetDefaultServices();
        if (is_array($services) && !empty($services)) {
            foreach ($services as $services__key => $services__value) {
                $data[$services__key] = 0;
            }
        }
        $services = $this->settings->get('auto_translation_service');
        if (is_array($services) && !empty($services)) {
            foreach ($services as $services__key => $services__value) {
                $data[$services__value['provider']] = 0;
            }
        }
        $data_raw = $this->statsGetTranslatedCharsByService($since);
        foreach ($data_raw as $data_raw__value) {
            $data[$data_raw__value['service']] = $data_raw__value['length'];
        }
        return $data;
    }

    function statsGetCosts($service, $length)
    {
        if ($service === 'google') {
            return round($length * (20 / 1000000) * 0.88, 2);
        }
        if ($service === 'microsoft') {
            return round($length * (8.433 / 1000000), 2);
        }
        if ($service === 'deepl') {
            return round($length * (20 / 1000000), 2);
        }
        return 0;
    }

    function statsGetDefaultServices()
    {
        return [
            'google' => 'Google Translation API',
            'microsoft' => 'Microsoft Translation API',
            'deepl' => 'DeepL Translation API'
        ];
    }

    function statsGetLabelForService($service)
    {
        $services = $this->statsGetDefaultServices();
        if (array_key_exists($service, $services)) {
            return $services[$service];
        }
        $service_data = $this->settings->getAutoTranslationServiceData($service);
        if ($service_data !== null && @$service_data['label'] != '') {
            return $service_data['label'];
        }
        return $service;
    }

    function statsLoadOnce()
    {
        if ($this->stats !== null) {
            return;
        }
        $this->stats = $this->statsGetTranslatedCharsByServiceCompact(date('Y-m-d H:i:s', strtotime('now - 30 days')));
    }

    function statsThrottlingIsActive($service)
    {
        $this->statsLoadOnce();
        $data = $this->settings->getAutoTranslationServiceData($service);
        if ($data === null || @$data['throttle_chars_per_month'] == '') {
            return false;
        }
        return $this->stats[$service] > $data['throttle_chars_per_month'];
    }

    function statsIncreaseCharLengthForService($service, $length)
    {
        $this->statsLoadOnce();
        $this->stats[$service] += $length;
    }

    function statsReset()
    {
        $this->stats = null;
    }
}
