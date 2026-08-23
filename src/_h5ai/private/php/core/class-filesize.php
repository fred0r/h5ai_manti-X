<?php

class Filesize {
    private static $cache = [];

    public static function getSize($path, $withFoldersize, $withDu) {
        $fs = new Filesize();
        return $fs->size($path, $withFoldersize, $withDu);
    }

    public static function getCachedSize($path, $withFoldersize, $withDu) {
        if (array_key_exists($path, Filesize::$cache)) {
            return Filesize::$cache[$path];
        }

        $size = Filesize::getSize($path, $withFoldersize, $withDu);

        Filesize::$cache[$path] = $size;
        return $size;
    }


    private function __construct() {}

    private function read_dir($path) {
        $paths = [];
        if (is_dir($path)) {
            $names = @scandir($path);
            if (!is_array($names)) {
                return $paths;
            }
            foreach ($names as $name) {
                if ($name !== '.' && $name !== '..') {
                    $paths[] = $path . '/' . $name;
                }
            }
        }
        return $paths;
    }

    private function php_filesize($path, $recursive = false) {
        $visited = [];
        return $this->php_filesize_recursive($path, $recursive, $visited);
    }

    private function php_filesize_recursive($path, $recursive, &$visited) {
        // if (PHP_INT_SIZE < 8) {
        // }
        if (is_link($path)) {
            return 0;
        }

        $size = @filesize($path);

        if (!is_dir($path) || !$recursive) {
            return $size;
        }

        $real_path = realpath($path);
        if ($real_path === false || isset($visited[$real_path])) {
            return 0;
        }
        $visited[$real_path] = true;

        foreach ($this->read_dir($path) as $p) {
            $child_size = $this->php_filesize_recursive($p, true, $visited);
            if ($child_size !== false) {
                $size += $child_size;
            }
        }
        return $size;
    }


    private function exec($cmdv) {
        $output = '';
        $error = '';
        $rc = Util::proc_open_cmdv($cmdv, $output, $error, 30, 1048576);
        return $rc === 0 ? preg_split('/\r?\n/', trim($output)) : [];
    }

    private function exec_du_all($paths) {
        $cmdv = array_merge(['du', '-sb', '--'], $paths);
        $lines = $this->exec($cmdv);

        $sizes = [];
        foreach ($lines as $line) {
            $parts = preg_split('/[\s]+/', $line, 2);
            $size = intval($parts[0], 10);
            $path = $parts[1];
            $sizes[$path] = $size;
        }
        return $sizes;
    }

    private function exec_du($path) {
        $sizes = $this->exec_du_all([$path]);
        return $sizes[$path] ?? null;
    }


    private function size($path, $withFoldersize = false, $withDu = false) {
        if (is_file($path)) {
            return $this->php_filesize($path);
        }

        if (is_dir($path) && $withFoldersize) {
            if ($withDu) {
                $size = $this->exec_du($path);
                if ($size !== null) {
                    return $size;
                }
            }

            return $this->php_filesize($path, true);
        }

        return null;
    }
}
