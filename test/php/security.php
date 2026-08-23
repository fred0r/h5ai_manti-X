<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/_h5ai/private/php/core/class-util.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/core/class-json.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/core/class-request.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/core/class-session.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/core/class-context.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/core/class-theme.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/core/class-filesize.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/core/class-item.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/core/class-fallback.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/ext/class-search.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/ext/class-archive.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/ext/class-thumb.php';
require_once __DIR__ . '/../../src/_h5ai/private/php/ext/class-custom.php';

final class SecurityTestSetup {
    private array $values;

    public function __construct(array $values) {
        $this->values = $values;
    }

    public function get(string $key): mixed {
        return $this->values[$key];
    }
}

function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function write_options(string $path, string $passhash): void {
    $options = [
        'passhash' => $passhash,
        'view' => [
            'hidden' => ['^\\.', '^_', '^_h5ai'],
            'hideIf403' => true,
            'unmanaged' => []
        ],
        'custom' => ['enabled' => true, 'stopSearchingAtRoot' => true, 'maxBytes' => 8],
        'foldersize' => ['enabled' => false, 'type' => 'php'],
        'search' => ['enabled' => true, 'maxDepth' => 8, 'maxResults' => 20, 'maxPatternLength' => 64]
    ];
    file_put_contents($path, json_encode($options, JSON_THROW_ON_ERROR));
}

$fixture = sys_get_temp_dir() . '/h5ai-security-' . getmypid();
$root = $fixture . '/root';
$outside = $fixture . '/outside';
$private = $root . '/_h5ai/private';
$public = $root . '/_h5ai/public';
$conf = $private . '/conf';

foreach ([$root, $outside, $conf, $private . '/cache', $public . '/cache', $root . '/listed', $root . '/base', $root . '/sibling'] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
}

$default_hash = hash('sha512', '');
write_options($conf . '/options.json', $default_hash);
file_put_contents($conf . '/types.json', '{}');
file_put_contents($outside . '/secret.txt', 'outside');
file_put_contents($root . '/listed/<img onerror=alert(1)>.txt', 'listed');
file_put_contents($root . '/base/inside.txt', 'inside');
file_put_contents($root . '/base/_h5ai.header.html', '123456789');
file_put_contents($root . '/sibling/secret.txt', 'sibling');

if (function_exists('symlink')) {
    @symlink($outside, $root . '/outside-link');
    @symlink($root . '/listed', $root . '/listed/loop');
    @symlink($outside . '/secret.txt', $root . '/base/_h5ai.footer.html');
}

$setup = new SecurityTestSetup([
    'ROOT_PATH' => $root,
    'ROOT_HREF' => '/',
    'PUBLIC_PATH' => $public,
    'PUBLIC_HREF' => '/_h5ai/public/',
    'PRIVATE_PATH' => $private,
    'CONF_PATH' => $conf,
    'FILE_PREFIX' => '_h5ai',
    'REQUEST_METHOD' => 'GET',
    'REQUEST_HREF' => '/',
    'HTTP_USER_AGENT' => 'security-test',
    'HAS_CMD_DU' => false
]);
$session_data = [];
$context = new Context(new Session($session_data), new Request([], '', ''), $setup);

check($context->to_path('/../outside/secret.txt') === null, 'plain traversal must be rejected');
check($context->to_path('/%2e%2e/outside/secret.txt') === null, 'encoded traversal must be rejected');
if (is_link($root . '/outside-link')) {
    check($context->to_path('/outside-link/secret.txt') === null, 'external symlinks must be rejected');
}
check($context->is_managed_file_path($root . '/base/inside.txt'), 'in-root visible file should be managed');

$custom = (new Custom($context))->get_customizations('/base/');
check($custom['header']['content'] === null, 'oversized custom HTML must not be loaded');
check($custom['footer']['content'] === null, 'custom HTML symlinks must remain inside the document root');

$fallback = (new Fallback($context))->get_html($root . '/listed');
check(!str_contains($fallback, '<img onerror=alert(1)>'), 'fallback labels must not contain active markup');
check(str_contains($fallback, '&lt;img onerror=alert(1)&gt;.txt'), 'fallback labels should be HTML escaped');

$search = new Search($context);
$results = $search->get_items('/listed/', '.*', false);
check(count($results) <= 20, 'search must obey its result bound and terminate symlink loops');
check((new Search($context))->get_items('/listed/', '[', false) === [], 'invalid search regex must be rejected');

$archive = new Archive($context);
check(!$archive->prepare('/base/', ['/sibling/secret.txt'], 100, 1048576), 'archive selections must remain below their base');
check((new Archive($context))->prepare('/base/', ['/base/inside.txt'], 100, 1048576), 'valid archive selection should be accepted');
check((new Archive($context))->prepare('/base/', ['/base/'], 100, 1048576), 'selecting the archive base should be accepted');

$csrf = $context->get_csrf_token();
check(strlen($csrf) === 64 && $context->validate_csrf_token($csrf), 'CSRF token must validate');
check(!$context->login_admin(''), 'the default empty-password hash must not grant admin access');

write_options($conf . '/options.json', hash('sha512', 'legacy-secret'));
$legacy_session = [];
$legacy_context = new Context(new Session($legacy_session), new Request([], '', ''), $setup);
check($legacy_context->login_admin('legacy-secret'), 'legacy SHA-512 password hashes should remain compatible');

write_options($conf . '/options.json', password_hash('modern-secret', PASSWORD_DEFAULT));
$modern_session = [];
$modern_context = new Context(new Session($modern_session), new Request([], '', ''), $setup);
check($modern_context->login_admin('modern-secret'), 'password_hash credentials should authenticate');
check(!$modern_context->login_admin('wrong-secret'), 'invalid modern credentials must be rejected');

if (function_exists('imagepng')) {
    $gd_image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($gd_image);
    $png_data = ob_get_clean();
    imagedestroy($gd_image);
    $png_stream = fopen('php://temp', 'r+');
    fwrite($png_stream, $png_data);
    check(!(new Image(null, 1, 1048576))->set_source_data($png_stream), 'oversized decoded images must be rejected before GD decoding');
    rewind($png_stream);
    check(!(new Image(null, 100, 1))->set_source_data($png_stream), 'oversized encoded images must be rejected');
    fclose($png_stream);
}

$unsafe_options = [
    'passhash' => $default_hash,
    'resources' => ['styles' => ['x" onload="alert(1)'], 'scripts' => []],
    'view' => [
        'fonts' => ['safe font', '</style><script>alert(1)</script>'],
        'fontsMono' => [],
        'theme' => '../../outside'
    ]
];
file_put_contents($conf . '/options.json', json_encode($unsafe_options, JSON_THROW_ON_ERROR));
$unsafe_context = new Context(new Session($session_data), new Request([], '', ''), $setup);
$head_html = $unsafe_context->get_x_head_html();
check(!str_contains($head_html, 'onload="alert(1)'), 'resource attributes must be HTML escaped');
check(!str_contains($head_html, '</style><script>'), 'unsafe font names must be rejected');
check((new Theme($unsafe_context))->get_icons() === [], 'theme names must not traverse outside the theme directory');

fwrite(STDOUT, "PHP security tests passed\n");
