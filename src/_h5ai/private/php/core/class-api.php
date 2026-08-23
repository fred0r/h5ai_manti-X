<?php

class Api {
    private $context;
    private $request;
    private $setup;

    public function __construct($context) {
        $this->context = $context;
        $this->request = $context->get_request();
        $this->setup = $context->get_setup();
    }

    public function apply() {
        $csrf = $this->request->query_string('_csrf', Util::NO_DEFAULT, 64);
        Util::json_fail(Util::ERR_FAILED, 'invalid request token', !$this->context->validate_csrf_token($csrf), 403);

        $action = $this->request->query_string('action', Util::NO_DEFAULT, 32);
        $supported = ['download', 'get', 'login', 'logout'];
        Util::json_fail(Util::ERR_UNSUPPORTED, 'unsupported action', !in_array($action, $supported, true));

        $methodname = 'on_' . $action;
        $this->$methodname();
    }

    private function on_download() {
        Util::json_fail(Util::ERR_DISABLED, 'download disabled', !$this->context->query_option('download.enabled', false));

        $as = $this->request->query_string('as', Util::NO_DEFAULT, 255);
        $type = $this->request->query_string('type', Util::NO_DEFAULT, 32);
        $base_href = $this->request->query_string('baseHref', Util::NO_DEFAULT, 4096);
        $hrefs = $this->request->query('hrefs', '');
        $configured_type = $this->context->query_option('download.type', 'php-tar');

        Util::json_fail(Util::ERR_UNSUPPORTED, 'unsupported download type', !in_array($type, ['php-tar', 'shell-tar', 'shell-zip'], true));
        Util::json_fail(Util::ERR_UNSUPPORTED, 'download type is not enabled', $type !== $configured_type, 403);
        Util::json_fail(Util::ERR_UNSUPPORTED, 'tar command is not available', $type === 'shell-tar' && !$this->setup->get('HAS_CMD_TAR'));
        Util::json_fail(Util::ERR_UNSUPPORTED, 'zip command is not available', $type === 'shell-zip' && !$this->setup->get('HAS_CMD_ZIP'));

        $archive = new Archive($this->context);
        $max_entries = min(100000, max(1, (int)$this->context->query_option('download.maxEntries', 10000)));
        $max_bytes = min(107374182400, max(1, (int)$this->context->query_option('download.maxBytes', 5368709120)));
        $process_timeout = min(3600, max(1, (int)$this->context->query_option('download.processTimeout', 300)));
        Util::json_fail(
            Util::ERR_FAILED,
            'invalid or oversized archive selection',
            !$archive->prepare($base_href, $hrefs, $max_entries, $max_bytes)
        );

        $as = $this->safe_download_name($as, $type === 'shell-zip' ? 'zip' : 'tar');

        set_time_limit($process_timeout);
        session_write_close();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $as['ascii'] . '"; filename*=UTF-8\'\'' . rawurlencode($as['utf8']));
        header('Connection: close');
        $ok = $archive->output($type, $process_timeout);

        if (!$ok) {
            Logger::log('archive command failed', ['type' => $type]);
        }
        exit;
    }

    private function safe_download_name($name, $extension) {
        $name = str_replace(["\r", "\n", "\0", '/', '\\'], '_', trim($name));
        if (!str_ends_with(strtolower($name), '.' . $extension)) {
            $name .= '.' . $extension;
        }
        if ($name === '.' . $extension) {
            $name = 'download.' . $extension;
        }
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
        $utf8 = function_exists('mb_substr') ? mb_substr($name, 0, 180) : substr($name, 0, 180);
        return ['ascii' => substr($ascii, 0, 180), 'utf8' => $utf8];
    }

    private function on_get() {
        $response = [];

        foreach (['langs', 'options', 'types'] as $name) {
            if ($this->request->query_boolean($name, false)) {
                $methodname = 'get_' . $name;
                $response[$name] = $this->context->$methodname();
            }
        }

        if ($this->request->query_boolean('setup', false)) {
            $response['setup'] = $this->setup->to_jsono($this->context->is_admin());
        }

        if ($this->request->query_boolean('theme', false)) {
            $theme = new Theme($this->context);
            $response['theme'] = $theme->get_icons();
        }

        if ($this->request->query('items', false)) {
            $href = $this->request->query_string('items.href', Util::NO_DEFAULT, 4096);
            $what = $this->request->query_numeric('items.what');
            Util::json_fail(Util::ERR_ILLIGAL_PARAM, 'parameter \'items.what\' is outside the supported range', $what < 0 || $what > 3);
            $response['items'] = $this->context->get_items($href, $what);
        }

        if ($this->request->query('custom', false)) {
            Util::json_fail(Util::ERR_DISABLED, 'custom disabled', !$this->context->query_option('custom.enabled', false));
            $href = $this->request->query_string('custom', Util::NO_DEFAULT, 4096);
            $custom = new Custom($this->context);
            $response['custom'] = $custom->get_customizations($href);
        }

        if ($this->request->query('l10n', false)) {
            Util::json_fail(Util::ERR_DISABLED, 'l10n disabled', !$this->context->query_option('l10n.enabled', false));
            $iso_codes = $this->request->query_array('l10n', Util::NO_DEFAULT, 64);
            $iso_codes = array_filter($iso_codes);
            $response['l10n'] = $this->context->get_l10n($iso_codes);
        }

        if ($this->request->query('search', false)) {
            Util::json_fail(Util::ERR_DISABLED, 'search disabled', !$this->context->query_option('search.enabled', false));
            $href = $this->request->query_string('search.href', Util::NO_DEFAULT, 4096);
            $pattern = $this->request->query_string('search.pattern', Util::NO_DEFAULT, 256);
            $ignorecase = $this->request->query_boolean('search.ignorecase', false);
            $search = new Search($this->context);
            $response['search'] = $search->get_items($href, $pattern, $ignorecase);
        }

        if ($this->request->query('thumbs', false)) {
            Util::json_fail(Util::ERR_DISABLED, 'thumbnails disabled', !$this->context->query_option('thumbnails.enabled', false));
            Util::json_fail(Util::ERR_UNSUPPORTED, 'thumbnails not supported', !$this->setup->get('HAS_PHP_JPEG'));
            $thumbs = $this->request->query_array('thumbs', Util::NO_DEFAULT, 100);
            [$response['thumbs'], $response['filetypes']] = $this->context->get_thumbs($thumbs);
        }

        Util::json_exit($response);
    }

    private function on_login() {
        $pass = $this->request->query_string('pass', Util::NO_DEFAULT, 1024);
        Util::json_exit(['asAdmin' => $this->context->login_admin($pass)]);
    }

    private function on_logout() {
        Util::json_exit(['asAdmin' => $this->context->logout_admin()]);
    }
}
