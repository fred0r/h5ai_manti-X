<?php

class Util {
    const ERR_MISSING_PARAM = 'ERR_MISSING_PARAM';
    const ERR_ILLIGAL_PARAM = 'ERR_ILLIGAL_PARAM';
    const ERR_FAILED = 'ERR_FAILED';
    const ERR_DISABLED = 'ERR_DISABLED';
    const ERR_UNSUPPORTED = 'ERR_UNSUPPORTED';
    const NO_DEFAULT = 'NO_*@+#?!_DEFAULT';
    const RE_DELIMITER = '@';

    public static function normalize_path($path, $trailing_slash = false) {
        $path = preg_replace('#[\\\\/]+#', '/', $path);
        return preg_match('#^(\w:)?/$#', $path) ? $path : (rtrim($path, '/') . ($trailing_slash ? '/' : ''));
    }

    public static function json_exit($obj = [], $status = 200) {
        http_response_code($status);
        header('Content-type: application/json;charset=utf-8');
        echo json_encode($obj, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function json_fail($err, $msg = '', $cond = true, $status = 400) {
        if ($cond) {
            Util::json_exit(['err' => $err, 'msg' => $msg], $status);
        }
    }

    public static function html_escape($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public static function array_query($array, $keypath = '', $default = Util::NO_DEFAULT) {
        $value = $array;

        $keys = array_filter(explode('.', $keypath));
        foreach ($keys as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }

        return $value;
    }

    public static function starts_with($sequence, $head) {
        return substr($sequence, 0, strlen($head)) === $head;
    }

    public static function ends_with($sequence, $tail) {
        $len = strlen($tail);
        return $len === 0 ? true : substr($sequence, -$len) === $tail;
    }

    public static function wrap_pattern($pattern) {
        return Util::RE_DELIMITER . str_replace(Util::RE_DELIMITER, '\\' . Util::RE_DELIMITER, $pattern) . Util::RE_DELIMITER;
    }

    public static function passthru_cmd($cmd) {
        $rc = null;
        passthru($cmd, $rc);
        return $rc;
    }

    public static function passthru_cmdv($cmdv, $cwd = null) {
        $descriptorspec = [
            0 => ['pipe', 'r'],
            1 => ['file', 'php://output', 'wb'],
            2 => ['file', 'php://stderr', 'wb']
        ];
        $process = @proc_open($cmdv, $descriptorspec, $pipes, $cwd, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return -1;
        }
        fclose($pipes[0]);
        return proc_close($process);
    }

    public static function command_exists($name) {
        if (!is_string($name) || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
            return false;
        }
        $extensions = PHP_OS_FAMILY === 'Windows'
            ? array_filter(explode(PATH_SEPARATOR, getenv('PATHEXT') ?: '.EXE;.BAT;.CMD'))
            : [''];
        foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $dir) {
            foreach ($extensions as $extension) {
                $candidate = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name . $extension;
                if (is_file($candidate) && (PHP_OS_FAMILY === 'Windows' || is_executable($candidate))) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function exec_cmdv($cmdv, $capture = false, $redirect = false) {
        $cmd = implode(' ', array_map('escapeshellarg', $cmdv));

        if ($redirect) {
            // Redirect stderr to stdout (notably for ffmpeg)
            $cmd .= ' 2>&1'; // This cannot be shellarg-escaped
        }

        if ($capture){
            $lines = [];
            $rc = null;
            exec($cmd, $lines, $rc);
            return [$lines, $rc];
        }
        return exec($cmd);
    }

    public static function exec_0($cmd) {
        $lines = [];
        $rc = null;
        try {
            @exec($cmd, $lines, $rc);
            return $rc === 0;
        } catch (Exception $e) {}
        return false;
    }

    public static function proc_open_cmdv($cmdv, &$output, &$error, $timeout = 30, $max_output = 134217728, $cwd = null) {
        if (!is_array($cmdv) || count($cmdv) === 0 || !is_string($cmdv[0])) {
            return -1;
        }

        $descriptorspec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];
        $process = @proc_open($cmdv, $descriptorspec, $pipes, $cwd, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return -1;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        if (!is_resource($output)) {
            $output = '';
        }
        $error = '';
        $output_bytes = 0;
        $deadline = microtime(true) + max(1, (int)$timeout);
        $forced_exit = null;
        $last_status = null;

        while (!feof($pipes[1]) || !feof($pipes[2])) {
            if (microtime(true) >= $deadline) {
                $forced_exit = 124;
                $error .= '\nprocess timed out';
                proc_terminate($process, 9);
                break;
            }

            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }
            $write = null;
            $except = null;
            if (count($read) > 0) {
                @stream_select($read, $write, $except, 0, 200000);
            }

            foreach ($read as $stream) {
                $chunk = fread($stream, 8192);
                if ($chunk === false || $chunk === '') {
                    continue;
                }
                if ($stream === $pipes[1]) {
                    $output_bytes += strlen($chunk);
                    if ($output_bytes > $max_output) {
                        $forced_exit = 125;
                        $error .= '\nprocess output limit exceeded';
                        proc_terminate($process, 9);
                        break 2;
                    }
                    if (is_resource($output)) {
                        fwrite($output, $chunk);
                    } else {
                        $output .= $chunk;
                    }
                } elseif (strlen($error) < 65536) {
                    $error .= substr($chunk, 0, 65536 - strlen($error));
                }
            }

            $last_status = proc_get_status($process);
            if (!$last_status['running'] && feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit_code = proc_close($process);
        if ($forced_exit !== null) {
            return $forced_exit;
        }
        if ($exit_code === -1 && is_array($last_status) && !$last_status['running']) {
            return $last_status['exitcode'];
        }
        return $exit_code;
    }

    public static function filesize($context, $path) {
        $withFoldersize = $context->query_option('foldersize.enabled', false);
        $withDu = $context->get_setup()->get('HAS_CMD_DU') && $context->query_option('foldersize.type', null) === 'shell-du';
        return Filesize::getCachedSize($path, $withFoldersize, $withDu);
    }

    public static function get_mimetype($source_path) {
        //return mime_content_type($filename);
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($source_path);
        return is_string($mime) ? $mime : 'application/octet-stream';
    }

    public static function log($log_msg, $filename = __DIR__."/../../cache/debug.log") {
        $log_msg = str_replace(["\r", "\n"], ' ', (string)$log_msg);
        file_put_contents($filename, date('Y-m-d H:i:s')." ". $log_msg . PHP_EOL, FILE_APPEND);
    }
}
