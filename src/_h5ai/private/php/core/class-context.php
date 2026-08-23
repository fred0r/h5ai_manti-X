<?php

class Context {
    private static $DEFAULT_PASSHASH = 'cf83e1357eefb8bdf1542850d66d8007d620e4050b5715dc83f4a921d36ce9ce47d0d13c5d85f2b0ff8318d2877eec2f63b931bd47417a81a538327af927da3e';
    private static $AS_ADMIN_SESSION_KEY = 'AS_ADMIN';
    private static $CSRF_SESSION_KEY = 'CSRF_TOKEN';
    private static $LOGIN_FAILURES_SESSION_KEY = 'LOGIN_FAILURES';
    private static $LOGIN_LOCK_SESSION_KEY = 'LOGIN_LOCK_UNTIL';
    private static $L10N_ISO_CODES = array(
        'af', 'bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'he',
        'hi', 'hr', 'hu', 'id', 'it', 'ja','ko', 'lv', 'nb', 'nl', 'pl',
        'pt-br', 'pt-pt', 'ro', 'ru', 'sk', 'sl', 'sr', 'sv', 'tr', 'uk',
        'zh-cn', 'zh-tw'
    );

    private $session;
    private $request;
    private $setup;
    private $options;
    private $passhash;
    private $types;

    public function __construct($session, $request, $setup) {
        $this->session = $session;
        $this->request = $request;
        $this->setup = $setup;

        $this->options = Json::load($this->setup->get('CONF_PATH') . '/options.json');
        if (!is_array($this->options)) {
            $this->options = [];
        }

        $passhash = $this->query_option('passhash', '');
        $this->passhash = is_string($passhash) ? $passhash : '';
        $this->options['hasCustomPasshash'] = $this->has_custom_passhash();
        unset($this->options['passhash']);
    }

    public function get_session() {
        return $this->session;
    }

    public function get_request() {
        return $this->request;
    }

    public function get_setup() {
        return $this->setup;
    }

    public function get_options() {
        return $this->options;
    }

    public function query_option($keypath = '', $default = null) {
        return Util::array_query($this->options, $keypath, $default);
    }

    public function get_types() {
        if (!isset($this->types)) {
            $this->types = Json::load($this->setup->get('CONF_PATH') . '/types.json');
            if (!is_array($this->types)) {
                $this->types = [];
            }
        }
        return $this->types;
    }

    public function login_admin($pass) {
        $lock_until = (int)$this->session->get(Context::$LOGIN_LOCK_SESSION_KEY, 0);
        if ($lock_until > time()) {
            $this->session->set(Context::$AS_ADMIN_SESSION_KEY, false);
            return false;
        }

        $valid = false;
        if ($this->has_custom_passhash()) {
            $password_info = password_get_info($this->passhash);
            if ($password_info['algo'] !== null) {
                $valid = password_verify($pass, $this->passhash);
            } elseif (preg_match('/^[a-f0-9]{128}$/i', $this->passhash)) {
                $valid = hash_equals(strtolower($this->passhash), hash('sha512', $pass));
            }
        }

        $this->session->set(Context::$AS_ADMIN_SESSION_KEY, $valid);
        if ($valid) {
            $this->session->set(Context::$LOGIN_FAILURES_SESSION_KEY, 0);
            $this->session->set(Context::$LOGIN_LOCK_SESSION_KEY, 0);
            $this->session->regenerate();
        } else {
            $failures = (int)$this->session->get(Context::$LOGIN_FAILURES_SESSION_KEY, 0) + 1;
            if ($failures >= 5) {
                $this->session->set(Context::$LOGIN_FAILURES_SESSION_KEY, 0);
                $this->session->set(Context::$LOGIN_LOCK_SESSION_KEY, time() + 60);
            } else {
                $this->session->set(Context::$LOGIN_FAILURES_SESSION_KEY, $failures);
            }
        }
        return $valid;
    }

    public function logout_admin() {
        $this->session->set(Context::$AS_ADMIN_SESSION_KEY, false);
        $this->session->regenerate();
        return $this->session->get(Context::$AS_ADMIN_SESSION_KEY);
    }

    private function has_custom_passhash() {
        return $this->passhash !== '' && !hash_equals(strtolower(Context::$DEFAULT_PASSHASH), strtolower($this->passhash));
    }

    public function get_csrf_token() {
        $token = $this->session->get(Context::$CSRF_SESSION_KEY, '');
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            $token = bin2hex(random_bytes(32));
            $this->session->set(Context::$CSRF_SESSION_KEY, $token);
        }
        return $token;
    }

    public function validate_csrf_token($token) {
        return is_string($token) && hash_equals($this->get_csrf_token(), $token);
    }

    public function is_admin() {
        return $this->session->get(Context::$AS_ADMIN_SESSION_KEY);
    }

    public function is_api_request() {
        return strtolower($this->setup->get('REQUEST_METHOD')) === 'post';
    }

    public function is_info_request() {
        return Util::starts_with($this->setup->get('REQUEST_HREF') . '/', $this->setup->get('PUBLIC_HREF'));
    }

    public function is_text_browser() {
        return preg_match('/curl|links|lynx|w3m/i', $this->setup->get('HTTP_USER_AGENT')) === 1;
    }

    public function is_fallback_mode() {
        return $this->query_option('view.fallbackMode', false) || $this->is_text_browser();
    }

    public function to_href($path, $trailing_slash = true) {
        if (!is_string($path) || !$this->is_path_within_root($path)) {
            return null;
        }
        $rel_path = substr($path, strlen($this->setup->get('ROOT_PATH')));
        $parts = explode('/', $rel_path);
        $encoded_parts = [];
        foreach ($parts as $part) {
            if ($part != '') {
                $encoded_parts[] = rawurlencode($part);
            }
        }

        return Util::normalize_path($this->setup->get('ROOT_HREF') . implode('/', $encoded_parts), $trailing_slash);
    }

    public function to_path($href) {
        if (!is_string($href) || $href === '' || str_contains($href, "\0")) {
            return null;
        }

        $parts = parse_url($href);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || !isset($parts['path'])) {
            return null;
        }

        $root_href = Util::normalize_path($this->setup->get('ROOT_HREF'), true);
        $href_path = Util::normalize_path($parts['path'], str_ends_with($parts['path'], '/'));
        $root_without_slash = rtrim($root_href, '/');
        if ($root_href !== '/' && $href_path !== $root_without_slash && !str_starts_with($href_path, $root_href)) {
            return null;
        }
        if ($root_href === '/' && !str_starts_with($href_path, '/')) {
            return null;
        }

        $rel_href = $root_href === '/' ? ltrim($href_path, '/') : substr($href_path, strlen($root_href));
        $decoded = rawurldecode($rel_href);
        if (str_contains($decoded, "\0") || str_contains($decoded, '\\')) {
            return null;
        }
        foreach (explode('/', $decoded) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }

        $path = Util::normalize_path($this->setup->get('ROOT_PATH') . '/' . $decoded, false);
        return $this->is_path_within_root($path) ? $path : null;
    }

    public function is_path_within_root($path) {
        return $this->is_path_within($path, $this->setup->get('ROOT_PATH'));
    }

    public function is_path_within($path, $root) {
        if (!is_string($path) || !is_string($root) || str_contains($path, "\0")) {
            return false;
        }
        $real_path = realpath($path);
        $real_root = realpath($root);
        if ($real_path === false || $real_root === false) {
            return false;
        }
        $real_path = Util::normalize_path($real_path, false);
        $real_root = Util::normalize_path($real_root, false);
        if (PHP_OS_FAMILY === 'Windows') {
            $real_path = strtolower($real_path);
            $real_root = strtolower($real_root);
        }
        return $real_path === $real_root || str_starts_with($real_path, $real_root . '/');
    }

    private function is_protected_path($path) {
        return $this->is_path_within($path, $this->setup->get('PUBLIC_PATH'))
            || $this->is_path_within($path, $this->setup->get('PRIVATE_PATH'));
    }

    public function is_managed_file_path($path) {
        return is_string($path)
            && is_file($path)
            && is_readable($path)
            && $this->is_path_within_root($path)
            && !$this->is_protected_path($path)
            && !$this->is_hidden(basename($path))
            && $this->is_managed_path(dirname($path));
    }

    public function is_safe_readable_file_path($path) {
        return is_string($path)
            && is_file($path)
            && is_readable($path)
            && $this->is_path_within_root($path)
            && !$this->is_protected_path($path);
    }

    public function is_safe_thumbnail_source($path) {
        return $this->is_safe_readable_file_path($path);
    }

    public function is_hidden($name) {
        if ($name === '.' || $name === '..') {
            return true;
        }

        $patterns = $this->query_option('view.hidden', []);
        if (!is_array($patterns)) {
            return false;
        }
        foreach ($patterns as $re) {
            if (!is_string($re) || strlen($re) > 256) {
                continue;
            }
            $re = Util::wrap_pattern($re);
            if (@preg_match($re, $name) === 1) {
                return true;
            }
        }

        return false;
    }

    public function read_dir($path) {
        $names = [];
        if (is_dir($path) && $this->is_path_within_root($path)) {
            $entries = @scandir($path);
            if (!is_array($entries)) {
                return $names;
            }
            foreach ($entries as $name) {
                $entry_path = $path . '/' . $name;
                if (
                    $this->is_hidden($name)
                    || $this->is_hidden($this->to_href($path) . $name)
                    || !$this->is_path_within_root($entry_path)
                    || $this->is_protected_path($entry_path)
                    || (!is_readable($entry_path) && $this->query_option('view.hideIf403', false))
                ) {
                    continue;
                }
                $names[] = $name;
            }
        }
        return $names;
    }

    public function is_managed_href($href) {
        $path = $this->to_path($href);
        return $path !== null && $this->is_managed_path($path);
    }

    public function is_managed_path($path) {
        if (!is_string($path) || !is_dir($path) || !$this->is_path_within_root($path)) {
            return false;
        }

        if ($this->is_protected_path($path)) {
            return false;
        }

        $unmanaged = $this->query_option('view.unmanaged', []);
        $unmanaged = is_array($unmanaged) ? $unmanaged : [];
        foreach ($unmanaged as $name) {
            if (is_string($name) && !str_contains($name, '/') && !str_contains($name, '\\')
                && file_exists($path . '/' . $name)) {
                return false;
            }
        }

        while ($path !== $this->setup->get('ROOT_PATH')) {
            if (@is_dir($path . '/_h5ai/private/conf')) {
                return false;
            }
            $parent_path = Util::normalize_path(dirname($path));
            if ($parent_path === $path) {
                return false;
            }
            $path = $parent_path;
        }
        return true;
    }

    public function get_current_path() {
        $current_href = Util::normalize_path($this->setup->get('REQUEST_HREF'), true);
        $current_path = $this->to_path($current_href);

        if ($current_path === null) {
            return $this->setup->get('ROOT_PATH');
        }
        if (!is_dir($current_path)) {
            $current_path = Util::normalize_path(dirname($current_path), false);
        }

        return $current_path;
    }

    public function get_items($href, $what) {
        if (!$this->is_managed_href($href)) {
            return [];
        }

        $cache = [];
        $folder = Item::get($this, $this->to_path($href), $cache);

        if ($what >= 3 && $folder !== null) {
            foreach ($folder->get_content($cache) as $item) {
                $item->get_content($cache);
            }
            $folder = $folder->get_parent($cache);
        }

        while ($what >= 2 && $folder !== null) {
            $folder->get_content($cache);
            $folder = $folder->get_parent($cache);
        }
        
        if ($what == 1 && $folder !== null) {
            $folder->get_content($cache);
        }

        uasort($cache, ['Item', 'cmp']);
        $result = [];
        foreach ($cache as $p => $item) {
            $result[] = $item->to_json_object();
        }

        include_once(__DIR__ . '/../ext/class-thumb.php');
        include_once(__DIR__ . '/../ext/class-cachedb.php');

        $db = new CacheDB($this->setup);
        $height = $this->options['thumbnails']['size'] ?? 240;
        $width = floor($height * (4 / 3));
        $supported_formats = ['png', 'jpg', 'jpeg', 'webp'];

        foreach ($result as &$item_obj) {
            if (isset($item_obj['managed'])) {
                $folder_path = $this->to_path($item_obj['href']);
                $thumb_dir = $folder_path . '/_thumb';

                if (is_dir($thumb_dir)) {
                    $files = @scandir($thumb_dir);
                    if ($files) {
                        foreach ($files as $file) {
                            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                            if (in_array($extension, $supported_formats, true)) {
                                $image_source_path = $thumb_dir . '/' . $file;
                                if (!$this->is_safe_thumbnail_source($image_source_path)) {
                                    continue;
                                }
                                $thumb_gen = new Thumb($this, $image_source_path, 'img', $db);
                                $thumb_href = $thumb_gen->thumb($width, $height);

                                if ($thumb_href) {
                                    $item_obj['thumbSquare'] = $thumb_href;
                                    $item_obj['thumbRational'] = $thumb_href;
                                }
                                break;
                            }
                        }
                    }
                }
            }
        }
        return $result;
    }

    public function get_langs() {
        $langs = [];
        $l10n_path = $this->setup->get('CONF_PATH') . '/l10n';
        if (is_dir($l10n_path)) {
            if ($dir = opendir($l10n_path)) {
                while (($file = readdir($dir)) !== false) {
                    if (Util::ends_with($file, '.json')) {
                        $translations = Json::load($l10n_path . '/' . $file);
                        if (is_array($translations) && isset($translations['lang'])) {
                            $langs[basename($file, '.json')] = $translations['lang'];
                        }
                    }
                }
                closedir($dir);
            }
        }
        ksort($langs);
        return $langs;
    }

    public function get_l10n($iso_codes) {
        $results = [];
        foreach ($iso_codes as $iso_code) {
            if (!is_string($iso_code) || !in_array($iso_code, Context::$L10N_ISO_CODES, true)) {
                continue;
            }
            $file = $this->setup->get('CONF_PATH') . '/l10n/' . $iso_code . '.json';
            $results[$iso_code] = Json::load($file);
            if (!is_array($results[$iso_code])) {
                $results[$iso_code] = [];
            }
            $results[$iso_code]['isoCode'] = $iso_code;
        }
        return $results;
    }

    public function get_thumbs($requests) {
        $hrefs = [];
        $thumbs = [];
        $filetypes = [];
        $height = $this->options['thumbnails']['size'] ?? 240;
        $width = floor($height * (4 / 3));
        $db = new CacheDB($this->setup);

        foreach ($requests as $req) {
            if (!is_array($req) || !isset($req['type'], $req['href']) || !is_string($req['type']) || !is_string($req['href'])) {
                $hrefs[] = null;
                $filetypes[] = null;
                continue;
            }
            if ($req['type'] === 'blocked') {
                $hrefs[] = null;
                $filetypes[] = null;
                continue;
            }
            $path = $this->to_path($req['href']);
            if ($path === null || (is_dir($path) ? !$this->is_managed_path($path) : !$this->is_managed_file_path($path))) {
                $hrefs[] = null;
                $filetypes[] = null;
                continue;
            }
            if (!array_key_exists($path, $thumbs)) {
                $thumbs[$path] = new Thumb($this, $path, $req['type'], $db);
            }
            else if ($thumbs[$path]->get_type()->name === 'file') {
                // File has already been mime tested and cannot have a thumbnail
                // Only applies if we request the same path again in the same request (security measure)
                $hrefs[] = null;
                $filetypes[] = 'file';
                continue;
            }

            $hrefs[] = $thumbs[$path]->thumb($width, $height);

            if (method_exists($thumbs[$path], 'get_type') && $thumbs[$path]->get_type()->was_wrong()) {
                $filetypes[] = $thumbs[$path]->get_type()->name;
            } else {
                $filetypes[] = null; // No client-side update needed.
            }
        }
        return [$hrefs, $filetypes];
    }

    private function prefix_x_head_href($href) {
        if (preg_match('@^(https?://|/)@i', $href)) {
            return $href;
        }
        return $this->setup->get('PUBLIC_HREF') . 'ext/' . $href;
    }

    private function get_fonts_html() {
        $fonts = $this->query_option('view.fonts', []);
        $fonts_mono = $this->query_option('view.fontsMono', []);
        $fonts = is_array($fonts) ? array_filter($fonts, [$this, 'is_safe_font_name']) : [];
        $fonts_mono = is_array($fonts_mono) ? array_filter($fonts_mono, [$this, 'is_safe_font_name']) : [];
        $fonts = array_map(fn($font) => '"' . addcslashes($font, '\\"') . '"', $fonts);
        $fonts_mono = array_map(fn($font) => '"' . addcslashes($font, '\\"') . '"', $fonts_mono);
        $html = '<style class="x-head">';
        if (sizeof($fonts) > 0) {
            $html .= '#root,input,select{font-family:' . implode(',', $fonts) . '!important}';
        }
        if (sizeof($fonts_mono) > 0) {
            $html .= 'pre,code{font-family:' . implode(',', $fonts_mono) . '!important}';
        }
        $html .= '</style>';
        return $html;
    }

    private function is_safe_font_name($font) {
        return is_string($font)
            && preg_match('/\A[\p{L}\p{N} ._+\-]{1,80}\z/u', $font) === 1;
    }

    public function get_x_head_html() {
        $scripts = $this->query_option('resources.scripts', []);
        $styles = $this->query_option('resources.styles', []);
        $scripts = is_array($scripts) ? $scripts : [];
        $styles = is_array($styles) ? $styles : [];
        $html = '';
        foreach ($styles as $href) {
            if (!is_string($href) || $href === '' || strlen($href) > 2048) {
                continue;
            }
            $html .= '<link rel="stylesheet" href="' . Util::html_escape($this->prefix_x_head_href($href)) . '" class="x-head">';
        }
        foreach ($scripts as $href) {
            if (!is_string($href) || $href === '' || strlen($href) > 2048) {
                continue;
            }
            $html .= '<script src="' . Util::html_escape($this->prefix_x_head_href($href)) . '" class="x-head"></script>';
        }
        $html .= $this->get_fonts_html();
        return $html;
    }
}
