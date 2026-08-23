<?php

class Custom {
    private static $EXTENSIONS = ['html', 'md'];
    private $context;

    public function __construct($context) {
        $this->context = $context;
    }

    private function read_custom_file($path, $name, &$content, &$type) {
        $file_prefix = $this->context->get_setup()->get('FILE_PREFIX');
        $max_bytes = min(10485760, max(1, (int)$this->context->query_option('custom.maxBytes', 1048576)));

        foreach (Custom::$EXTENSIONS as $ext) {
            $file = $path . '/' . $file_prefix . '.' . $name . '.' . $ext;
            if ($this->context->is_safe_readable_file_path($file)) {
                $size = @filesize($file);
                if ($size === false || $size > $max_bytes) {
                    continue;
                }
                $data = @file_get_contents($file, false, null, 0, $max_bytes + 1);
                if ($data === false || strlen($data) > $max_bytes) {
                    continue;
                }
                $content = $data;
                $type = $ext;
                return;
            }
        }
    }

    public function get_customizations($href) {
        if (!$this->context->query_option('custom.enabled', false)) {
            return [
                'header' => ['content' => null, 'type' => null],
                'footer' => ['content' => null, 'type' => null]
            ];
        }

        $path = $this->context->to_path($href);
        if ($path === null || !$this->context->is_managed_path($path)) {
            return [
                'header' => ['content' => null, 'type' => null],
                'footer' => ['content' => null, 'type' => null]
            ];
        }
        $root_path = $this->context->get_setup()->get('ROOT_PATH');

        $header = null;
        $header_type = null;
        $footer = null;
        $footer_type = null;

        $this->read_custom_file($path, 'header', $header, $header_type);
        $this->read_custom_file($path, 'footer', $footer, $footer_type);

        while ($header === null || $footer === null) {
            if ($header === null) {
                $this->read_custom_file($path, 'headers', $header, $header_type);
            }
            if ($footer === null) {
                $this->read_custom_file($path, 'footers', $footer, $footer_type);
            }
            if ($path === $root_path) {
                break;
            }
            $parent_path = Util::normalize_path(dirname($path));
            if ($parent_path === $path) {
                break;
            }

            // Never traverse above the configured web root.
            if (!$this->context->is_path_within($parent_path, $root_path)) {
                break;
            }
            $path = $parent_path;
        }

        return [
            'header' => ['content' => $header, 'type' => $header_type],
            'footer' => ['content' => $footer, 'type' => $footer_type]
        ];
    }
}
