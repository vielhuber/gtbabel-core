<?php
namespace gtbabel\core;

class Log
{
    private const SLUG_CONFLICTS_FILE = '/slug-conflicts.hashes';

    public $utils;
    public $settings;

    function __construct(?Utils $utils = null, ?Settings $settings = null)
    {
        $this->utils = $utils ?: new Utils();
        $this->settings = $settings ?: new Settings();
    }

    function setup()
    {
        $this->setupLogFolder();
    }

    function setupLogFolder()
    {
        if (!is_dir($this->getLogFolder())) {
            mkdir($this->getLogFolder(), 0777, true);
        }
        if (!file_exists($this->getLogFolder() . '/.htaccess')) {
            file_put_contents($this->getLogFolder() . '/.htaccess', 'Deny from all');
        }
    }

    function getLogFolder()
    {
        return $this->utils->getFileOrFolderWithAbsolutePath($this->settings->get('log_folder'));
    }

    function generalLogReset()
    {
        foreach ([$this->generalLogFilename(), $this->getLogFolder() . self::SLUG_CONFLICTS_FILE] as $filename) {
            if (is_file($filename)) {
                unlink($filename);
            }
        }
    }

    function logSlugConflicts(array $conflicts): void
    {
        if ($this->settings->get('log_folder') === null) {
            return;
        }
        $filename = $this->getLogFolder() . self::SLUG_CONFLICTS_FILE;
        if ($conflicts === [] && !is_file($filename)) {
            return;
        }

        $current = [];
        foreach ($conflicts as $conflict) {
            $current[hash('sha256', serialize($conflict))] = $conflict;
        }
        $file = fopen($filename, 'c+');
        if ($file === false) {
            return;
        }
        try {
            if (!flock($file, LOCK_EX)) {
                return;
            }
            $previous = $conflicts === [] || is_file($this->generalLogFilename()) ? stream_get_contents($file) : '';
            $hashes = implode("\n", array_keys($current));
            if ($previous === $hashes) {
                return;
            }
            $new = array_diff_key($current, array_flip(explode("\n", $previous)));
            if ($new !== []) {
                $this->generalLog(array_values($new));
            }
            rewind($file);
            ftruncate($file, 0);
            fwrite($file, $hashes);
        } finally {
            fclose($file);
        }
    }

    function generalLog(...$msg)
    {
        if (is_array($msg) && count($msg) === 1) {
            $msg = reset($msg);
        }
        $filename = $this->generalLogFilename();
        if (!file_exists($filename)) {
            file_put_contents($filename, '');
        }
        if (is_array($msg)) {
            $msg = print_r($msg, true);
        }
        if (is_object($msg)) {
            $msg = print_r((array) $msg, true);
        }
        $msg = date('Y-m-d H:i:s') . ': ' . $msg;
        file_put_contents($filename, $msg . PHP_EOL, FILE_APPEND);
    }

    function generalLogFilename()
    {
        return $this->getLogFolder() . '/general-log.txt';
    }

    function lb($message = '')
    {
        if (!isset($GLOBALS['performance'])) {
            $GLOBALS['performance'] = [];
        }
        $GLOBALS['performance'][] = ['time' => microtime(true), 'message' => $message];
    }

    function le()
    {
        $this->generalLog(
            'script ' .
                $GLOBALS['performance'][count($GLOBALS['performance']) - 1]['message'] .
                ' execution time: ' .
                number_format(
                    microtime(true) - $GLOBALS['performance'][count($GLOBALS['performance']) - 1]['time'],
                    5
                ) .
                ' seconds'
        );
        unset($GLOBALS['performance'][count($GLOBALS['performance']) - 1]);
        $GLOBALS['performance'] = array_values($GLOBALS['performance']);
    }
}
