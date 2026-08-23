# Hardened server configuration examples

These examples target current nginx, Apache httpd 2.4, and lighttpd 1.4 with
PHP-FPM. Replace the document root, host name, and PHP-FPM socket. Install the
contents of a release/build archive in the document root; never deploy `src`
directly.

For Apache, enable `mod_dir`, `mod_authz_core`, `mod_proxy`, and
`mod_proxy_fcgi`. For lighttpd, the example loads the access, FastCGI,
index-file, and response-header modules explicitly.

The important invariants are the same on every server:

1. Use `/_h5ai/public/index.php` as the final directory index.
2. Deny all of `/_h5ai` except `/_h5ai/public`.
3. Execute only `/_h5ai/public/index.php` as PHP. In particular, never execute
   files written beneath `/_h5ai/public/cache`.
4. Keep request bodies at or below 1 MiB and leave native auto-indexing off.
5. Do not follow symlinks when users who can write content are not fully trusted.

Validate a changed configuration before reload:

```sh
nginx -t
apachectl -t
lighttpd -tt -f /etc/lighttpd/lighttpd.conf
```

The examples deliberately do not configure TLS, authentication, rate limiting,
or PHP-FPM pools because those are deployment-specific. Add them before exposing
a private collection or an untrusted upload tree. Serve attacker-controlled
active content such as HTML and SVG from a separate, cookieless origin or force
those formats to download; h5ai cannot apply headers to files served directly by
the web server.
