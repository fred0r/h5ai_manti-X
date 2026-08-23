<?php

class Theme {
    private static $EXTENSIONS = ['svg', 'png', 'jpg', 'jpeg', 'webp'];
    private $context;

    public function __construct($context) {
        $this->context = $context;
    }

    public function get_icons() {
        $public_path = $this->context->get_setup()->get('PUBLIC_PATH');
        $theme = $this->context->query_option('view.theme', '-NONE-');
        if (!is_string($theme) || preg_match('/\A[A-Za-z0-9._-]{1,80}\z/', $theme) !== 1) {
            return [];
        }
        $themes_path = $public_path . '/images/themes';
        $theme_path = $themes_path . '/' . $theme;

        $icons = [];

        if (is_dir($theme_path) && $this->context->is_path_within($theme_path, $themes_path)) {
            if ($dir = opendir($theme_path)) {
                while (($name = readdir($dir)) !== false) {
                    $path_parts = pathinfo($name);
                    if (isset($path_parts['extension'], $path_parts['filename'])
                        && in_array(strtolower($path_parts['extension']), Theme::$EXTENSIONS, true)) {
                        $icons[$path_parts['filename']] = $theme . '/' . $name;
                    }
                }
                closedir($dir);
            }
        }

        return $icons;
    }
}
