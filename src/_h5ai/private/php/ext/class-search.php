<?php

class Search {
    private $context;
    private $visited;
    private $result_count;
    private $scan_count;

    public function __construct($context) {
        $this->context = $context;
        $this->visited = [];
        $this->result_count = 0;
        $this->scan_count = 0;
    }

    public function get_paths($root, $pattern = null, $ignorecase = false, $depth = 0) {
        $paths = [];
        $max_depth = max(1, (int)$this->context->query_option('search.maxDepth', 32));
        $max_results = max(1, (int)$this->context->query_option('search.maxResults', 1000));
        $max_scanned_entries = max(1, (int)$this->context->query_option('search.maxScannedEntries', 100000));
        $max_pattern_length = max(1, (int)$this->context->query_option('search.maxPatternLength', 256));

        if (!is_string($pattern) || $pattern === '' || strlen($pattern) > $max_pattern_length
            || $depth > $max_depth || $this->result_count >= $max_results || $this->scan_count >= $max_scanned_entries
            || !$this->context->is_managed_path($root)) {
            return $paths;
        }

        $real_root = realpath($root);
        if ($real_root === false || isset($this->visited[$real_root])) {
            return $paths;
        }
        $this->visited[$real_root] = true;

        $re = Util::RE_DELIMITER . '(*LIMIT_MATCH=100000)(*LIMIT_DEPTH=1000)(?:'
            . str_replace(Util::RE_DELIMITER, '\\' . Util::RE_DELIMITER, $pattern)
            . ')' . Util::RE_DELIMITER . ($ignorecase ? 'i' : '');
        if (@preg_match($re, '') === false) {
            return $paths;
        }

        foreach ($this->context->read_dir($root) as $name) {
            $this->scan_count += 1;
            if ($this->scan_count > $max_scanned_entries) {
                break;
            }
            $path = $root . '/' . $name;
            if (@preg_match($re, basename($path)) === 1) {
                $paths[] = $path;
                $this->result_count += 1;
            }
            if ($this->result_count >= $max_results || $this->scan_count >= $max_scanned_entries) {
                break;
            }
            if (is_dir($path)) {
                $paths = array_merge($paths, $this->get_paths($path, $pattern, $ignorecase, $depth + 1));
            }
        }
        return $paths;
    }

    public function get_items($href, $pattern = null, $ignorecase = false) {
        $cache = [];
        $root = $this->context->to_path($href);
        if ($root === null) {
            return [];
        }
        $paths = $this->get_paths($root, $pattern, $ignorecase);
        $items = [];
        foreach ($paths as $path) {
            $item = Item::get($this->context, $path, $cache);
            if ($item !== null) {
                $items[] = $item->to_json_object();
            }
        }
        return $items;
    }
}
