# Security

## Deployment model

h5ai is a read-only directory index, not an access-control layer. Put private
collections behind authentication in the web server or an upstream proxy. The
PHP-FPM account should have read access only to content that h5ai is intended to
list, plus write access to these two cache directories:

* `_h5ai/private/cache`
* `_h5ai/public/cache`

Only `_h5ai/public` may be reachable over HTTP. `_h5ai/private`, source files,
configuration, and cache databases must remain inaccessible. Use one of the
[hardened server examples](docs/server-configs/README.md) instead of relying on
the application to compensate for an unsafe virtual host.

The application API resolves paths and symlinks before reading them and rejects
targets outside the configured document root. The web server still controls
ordinary static downloads. Disable symlink following at the server layer when
untrusted users can create links in the indexed tree, or isolate the service in
a container/chroot with no sensitive paths available.

Do not serve attacker-controlled HTML, SVG, XML, or other active content from
the same origin as h5ai. Those files are delivered directly by the web server
and can execute in that origin when opened. Put untrusted uploads on a separate
origin with no authentication cookies, force active formats to download, or
reject those formats at upload time.

## Administrator diagnostics

The shipped empty-password SHA-512 value does not permit administrator login.
Generate a password hash on the target host and place only the resulting hash in
`_h5ai/private/conf/options.json`:

```sh
php -r 'echo password_hash("replace-this-password", PASSWORD_DEFAULT), PHP_EOL;'
```

Legacy 128-character SHA-512 hashes are accepted for compatibility, but should
be replaced. The diagnostics login is session-throttled; add web-server rate
limits if the page is exposed to untrusted networks.

## Untrusted media

Thumbnail support can invoke GD, Fileinfo, FFmpeg/FFprobe, ImageMagick or
GraphicsMagick, Zip, and RAR parsers on listed files. h5ai bounds file size,
archive extraction, decoded pixels, subprocess output, and subprocess time, but
those native parsers remain a separate attack surface. Keep them patched and run
PHP-FPM with a dedicated, unprivileged account. If the content tree accepts
untrusted uploads, disable thumbnail families you do not require—or disable
thumbnails entirely—in `options.json`.

Folder sizing, recursive search, and archive download are intentionally
resource-intensive features. Their limits are configurable in `options.json`.
For a public deployment, consider disabling them and enforce connection and
request-rate limits in the web server.

## Reporting

Do not publish exploit details in a public issue. Use GitHub's private security
advisory workflow for the repository that supplied your build, and include the
release version, server/PHP versions, configuration shape, and a minimal
reproducer without real file contents or credentials.
