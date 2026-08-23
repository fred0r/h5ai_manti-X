<?php

class Bootstrap {
    private static $autopaths = ['core', 'ext'];
    private const MAX_REQUEST_BYTES = 1048576;

    public static function run() {
        spl_autoload_register(['Bootstrap', 'autoload']);
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        ini_set('pcre.backtrack_limit', '100000');
        ini_set('pcre.recursion_limit', '1000');
        self::send_security_headers();
        self::check_request_method();

        putenv('LANG=en_US.UTF-8');
        setlocale(LC_CTYPE, 'en_US.UTF-8');
        date_default_timezone_set(@date_default_timezone_get());

        $secure_cookie = isset($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
        $script_name = (string)($_SERVER['SCRIPT_NAME'] ?? '/_h5ai/public/index.php');
        $cookie_path = Util::normalize_path(dirname(dirname(dirname($script_name))), true);
        session_name('h5ai_session');
        $session_started = session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Strict',
            'cookie_secure' => $secure_cookie,
            'cookie_path' => $cookie_path,
            'use_only_cookies' => true,
            'use_strict_mode' => true
        ]);
        if (!$session_started) {
            http_response_code(500);
            exit;
        }

        $session = new Session($_SESSION);
        $request = new Request($_POST, self::read_request_body(), $_SERVER['CONTENT_TYPE'] ?? '');
        $setup = new Setup($request->query_boolean('refresh', false));
        $context = new Context($session, $request, $setup);
        $csrf_token = $context->get_csrf_token();

        if ($context->is_api_request()) {
            (new Api($context))->apply();
        } elseif ($context->is_info_request()) {
            $public_href = Util::html_escape($setup->get('PUBLIC_HREF'));
            $x_head_tags = $context->get_x_head_html();
            $fallback_mode = false;
            require __DIR__ . '/pages/info.php';
        } else {
            $public_href = Util::html_escape($setup->get('PUBLIC_HREF'));
            $x_head_tags = $context->get_x_head_html();
            $fallback_mode = $context->is_fallback_mode();
            $fallback_html = (new Fallback($context))->get_html();
            require __DIR__ . '/pages/index.php';
        }
    }

    private static function check_request_method() {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            header('Allow: GET, HEAD, POST');
            http_response_code(405);
            exit;
        }
    }

    private static function read_request_body() {
        $length = filter_var($_SERVER['CONTENT_LENGTH'] ?? 0, FILTER_VALIDATE_INT);
        if ($length !== false && $length > self::MAX_REQUEST_BYTES) {
            http_response_code(413);
            exit;
        }

        $body = file_get_contents('php://input', false, null, 0, self::MAX_REQUEST_BYTES + 1);
        if ($body === false || strlen($body) > self::MAX_REQUEST_BYTES) {
            http_response_code(413);
            exit;
        }
        return $body;
    }

    private static function send_security_headers() {
        header('Cache-Control: no-store');
        header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'self'; form-action 'self'; script-src 'self' https:; style-src 'self' 'unsafe-inline' https:; img-src 'self' data: blob: https:; media-src 'self' blob:; font-src 'self' data: https:; connect-src 'self'");
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Permissions-Policy: camera=(), geolocation=(), microphone=()');
        header('Referrer-Policy: same-origin');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header_remove('X-Powered-By');
    }

    public static function autoload($class_name) {
        $filename = 'class-' . strtolower($class_name) . '.php';

        foreach (Bootstrap::$autopaths as $path) {
            $file = __DIR__  . '/' . $path . '/' . $filename;
            if (file_exists($file)) {
                require_once $file;
                return true;
            }
        }
    }
}
