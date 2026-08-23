<?php

class Archive {
    const NULL_BYTE = "\0";

    private static $SEGMENT_SIZE = 16777216;  // 1024 * 1024 * 16 = 16MiB
    private $context;
    private $base_path;
    private $dirs;
    private $files;
    private $visited;
    private $entry_count;
    private $total_bytes;
    private $max_entries;
    private $max_bytes;
    private $valid;

    public function __construct($context) {
        $this->context = $context;
    }

    public function prepare($base_href, $hrefs, $max_entries, $max_bytes) {
        $this->base_path = $this->context->to_path($base_href);
        if ($this->base_path === null || !$this->context->is_managed_path($this->base_path)) {
            return false;
        }

        $this->dirs = [];
        $this->files = [];
        $this->visited = [];
        $this->entry_count = 0;
        $this->total_bytes = 0;
        $this->max_entries = $max_entries;
        $this->max_bytes = $max_bytes;
        $this->valid = true;

        $selection_requested = is_array($hrefs)
            ? count(array_filter($hrefs, fn($href) => is_string($href) && trim($href) !== '')) > 0
            : is_string($hrefs) && trim($hrefs) !== '';
        $this->add_hrefs($hrefs);

        if (!$selection_requested && count($this->dirs) === 0 && count($this->files) === 0) {
            $this->add_dir($this->base_path, '.');
        }

        return $this->valid && (count($this->dirs) > 0 || count($this->files) > 0);
    }

    public function output($type, $timeout = 300) {
        if ($type === 'php-tar') {
            return $this->php_tar($this->dirs, $this->files);
        } elseif ($type === 'shell-tar') {
            return $this->shell_cmd('tar', $timeout);
        } elseif ($type === 'shell-zip') {
            return $this->shell_cmd('zip', $timeout);
        }
        return false;
    }

    private function shell_cmd($type, $timeout) {
        $cmdv = $type === 'tar'
            ? array_merge(['tar', '--no-recursion', '-c', '--'], array_values($this->dirs), array_values($this->files))
            : array_merge(['zip', '-', '--'], array_values($this->dirs), array_values($this->files));
        $output = @fopen('php://output', 'wb');
        if (!is_resource($output)) {
            return false;
        }
        $error = '';
        $max_output = $this->max_bytes + ($this->max_entries * 2048) + 1048576;
        try {
            $rc = Util::proc_open_cmdv($cmdv, $output, $error, $timeout, $max_output, $this->base_path);
            if ($rc !== 0) {
                $error = str_replace(["\r", "\n"], ' ', substr($error, 0, 4096));
                Logger::log('archive subprocess failed', ['type' => $type, 'code' => $rc, 'error' => $error]);
            }
            return $rc === 0;
        } catch (Throwable $err) {
            return false;
        } finally {
            fclose($output);
        }
    }

    private function php_tar($dirs, $files) {
        $filesizes = [];
        $total_size = (512 * count($dirs)) + 1024;
        foreach (array_keys($files) as $real_file) {
            $size = filesize($real_file);

            $filesizes[$real_file] = $size;
            $total_size += 512 + $size;
            if ($size % 512 != 0) {
                $total_size += 512 - ($size % 512);
            }
        }

        header('Content-Length: ' . $total_size);

        foreach ($dirs as $real_dir => $archived_dir) {
            echo $this->php_tar_header($archived_dir, 0, @filemtime($real_dir . DIRECTORY_SEPARATOR . '.'), 5);
        }

        foreach ($files as $real_file => $archived_file) {
            $size = $filesizes[$real_file];

            echo $this->php_tar_header($archived_file, $size, @filemtime($real_file), 0);
            $this->print_file($real_file);

            if ($size % 512 != 0) {
                echo str_repeat(Archive::NULL_BYTE, 512 - ($size % 512));
            }
        }

        echo str_repeat(Archive::NULL_BYTE, 1024);

        return true;
    }

    private function php_tar_header($filename, $size, $mtime, $type) {
        $name = substr(basename($filename), -99);
        $prefix = substr(Util::normalize_path(dirname($filename)), -154);
        if ($prefix === '.') {
            $prefix = '';
        }

        $header =
            str_pad($name, 100, Archive::NULL_BYTE)  // filename [100]
            . ($type === 5 ? '0000755' : '0000644') . Archive::NULL_BYTE  // file mode [8]
            . '0000000' . Archive::NULL_BYTE  // uid [8]
            . '0000000' . Archive::NULL_BYTE  // gid [8]
            . str_pad(decoct($size), 11, '0', STR_PAD_LEFT) . Archive::NULL_BYTE  // file size [12]
            . str_pad(decoct($mtime), 11, '0', STR_PAD_LEFT) . Archive::NULL_BYTE  // file modification time [12]
            . '        '  // checksum [8]
            . str_pad($type, 1)  // file type [1]
            . str_repeat(Archive::NULL_BYTE, 100)  // linkname [100]
            . 'ustar' . Archive::NULL_BYTE  // magic [6]
            . '00'  // version [2]
            . str_repeat(Archive::NULL_BYTE, 80)  // uname, gname, defmajor, devminor [32 + 32 + 8 + 8]
            . str_pad($prefix, 155, Archive::NULL_BYTE)  // filename [155]
            . str_repeat(Archive::NULL_BYTE, 12);  // fill [12]
        assert(strlen($header) === 512);

        // checksum
        $checksum = array_sum(array_map('ord', str_split($header)));
        $checksum = str_pad(decoct($checksum), 6, '0', STR_PAD_LEFT) . Archive::NULL_BYTE . ' ';
        $header = substr_replace($header, $checksum, 148, 8);

        return $header;
    }

    private function print_file($file) {
        // Send file content in segments to not hit PHP's memory limit (default: 128M)
        if ($fd = fopen($file, 'rb')) {
            while (!feof($fd)) {
                print fread($fd, Archive::$SEGMENT_SIZE);
                @ob_flush();
                @flush();
            }
            fclose($fd);
        }
    }

    private function add_hrefs($hrefs) {
        if (!is_array($hrefs)) {
            $hrefs = array($hrefs);
        }

        foreach ($hrefs as $href) {
            if (!is_string($href) || trim($href) === '') {
                continue;
            }

            $href = Util::normalize_path($href, false);
            $d = dirname($href);
            $n = basename($href);
            $real_file = $this->context->to_path($href);

            if ($real_file !== null && $this->context->is_managed_href($d) && !$this->context->is_hidden($n)
                && $this->is_lexically_within_base($real_file)
                && $this->context->is_path_within($real_file, $this->base_path)) {

                $archived_file = $real_file === $this->base_path
                    ? '.'
                    : ltrim(substr($real_file, strlen(Util::normalize_path($this->base_path, true))), '/');

                if (is_dir($real_file)) {
                    $this->add_dir($real_file, $archived_file);
                } else {
                    $this->add_file($real_file, $archived_file);
                }
            }
        }
    }

    private function add_file($real_file, $archived_file) {
        if (!$this->valid || !$this->is_lexically_within_base($real_file)
            || !$this->context->is_path_within($real_file, $this->base_path)
            || !$this->context->is_managed_file_path($real_file)) {
            return;
        }

        $size = @filesize($real_file);
        if ($size === false || !$this->reserve_entry($size)) {
            return;
        }
        if (is_readable($real_file)) {
            $this->files[$real_file] = $archived_file;
        }
    }

    private function add_dir($real_dir, $archived_dir) {
        if (!$this->valid || !$this->is_lexically_within_base($real_dir)
            || !$this->context->is_path_within($real_dir, $this->base_path)
            || !$this->context->is_managed_path($real_dir)) {
            return;
        }

        $resolved = realpath($real_dir);
        if ($resolved === false || isset($this->visited[$resolved])) {
            return;
        }
        $this->visited[$resolved] = true;

        if ($this->reserve_entry(0)) {
            $this->dirs[$real_dir] = $archived_dir;

            $files = $this->context->read_dir($real_dir);
            foreach ($files as $file) {
                if (!$this->valid) {
                    break;
                }
                $real_file = $real_dir . '/' . $file;
                $archived_file = $archived_dir . '/' . $file;

                if (is_dir($real_file)) {
                    $this->add_dir($real_file, $archived_file);
                } else {
                    $this->add_file($real_file, $archived_file);
                }
            }
        }
    }

    private function is_lexically_within_base($path) {
        $path = Util::normalize_path($path, false);
        $base = Util::normalize_path($this->base_path, false);
        return $path === $base || str_starts_with($path, $base . '/');
    }

    private function reserve_entry($size) {
        if (!is_int($size) || $size < 0 || $this->entry_count + 1 > $this->max_entries
            || $size > $this->max_bytes - $this->total_bytes) {
            $this->valid = false;
            return false;
        }
        $this->entry_count += 1;
        $this->total_bytes += $size;
        return true;
    }
}
