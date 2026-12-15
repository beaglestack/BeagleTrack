# Install on a PHP web server

The source requires PHP **8.3 or newer** with a currently supported security patch level, libcurl **7.85 or newer**, cURL, PDO SQLite, SQLite3, Sodium, sessions, JSON, Filter, and Argon2id password hashing. The Debian distribution uses Apache, PHP 8.4 and SQLite. Node.js and Composer are unnecessary on the destination server. In 1.5.0, HTML recipes additionally require PHP 8.4 with DOM, XML recipes require DOM, and Unicode case transforms require mbstring.

To install the current public Stable, download the [native PHP ZIP](https://github.com/beaglestack/BeagleTrack/releases/download/v1.0.5/beagletrack-v1.0.5.zip) and its [SHA-256 checksum](https://github.com/beaglestack/BeagleTrack/releases/download/v1.0.5/beagletrack-v1.0.5.zip.sha256). To download and verify them on Linux, run these commands from a directory outside the web document root.

```sh
curl -fLO https://github.com/beaglestack/BeagleTrack/releases/download/v1.0.5/beagletrack-v1.0.5.zip
curl -fLO https://github.com/beaglestack/BeagleTrack/releases/download/v1.0.5/beagletrack-v1.0.5.zip.sha256
sha256sum -c beagletrack-v1.0.5.zip.sha256 && unzip beagletrack-v1.0.5.zip
```

1. Use the extracted `beagletrack/` directory as your application directory.
2. Create a separate private writable data directory. On Linux, grant only the PHP worker account access, for example `install -d -m 0700 -o www-data -g www-data /var/lib/beagletrack`. If this path is unsuitable, set `APP_DATA_DIR` to the absolute path through the Web server or PHP-FPM environment and provide the same value to CLI commands.
3. Expose only the package's `public/` directory, either as the domain document root or under an alias such as `/tracker/`. Setup refuses storage or application source within the effective document root. On shared hosting, confirm the provider can map only `public/` and provide an out-of-tree writable directory with the necessary PHP modules.
4. Restrict access to trusted clients through your web server or reverse proxy. Open the first-run form and enter a username and matching passwords. The first admitted visitor who completes the form becomes the administrator. Sign in after the wizard closes.
5. Confirm `?api=health` returns `{"ok":true}`. Direct HTTP requests for SQLite, secrets and files under `app/` or `bin/` must return 403 or 404.

Keep PHP `display_errors=Off` and enable private error logging. Set `APP_COOKIE_SECURE=1` when an HTTPS reverse proxy terminates TLS. See [configuration](../CONFIGURATION.md) for private INI settings.

## Apache

For a dedicated domain, set `DocumentRoot /srv/beagletrack/public`. For a subdirectory, retain the site's existing document root and add this mapping. Configure the normal PHP handler for `index.php` in the mapped directory.

```apacheconf
RedirectMatch 308 ^/tracker$ /tracker/
Alias /tracker/ /srv/beagletrack/public/
<Directory /srv/beagletrack/public>
    Require all granted
    AllowOverride None
    Options -Indexes
    DirectoryIndex index.php
</Directory>
```

## Nginx with PHP-FPM

Use the following subdirectory locations as a starting point. Adjust the dedicated FPM socket and keep the global document root outside the BeagleTrack application. Set the private storage path in the FPM pool. Nginx has not been exercised by the release smoke tests.

```nginx
location = /tracker { return 308 /tracker/; }
location = /tracker/ { rewrite ^ /tracker/index.php last; }
location ^~ /tracker/assets/ { alias /srv/beagletrack/public/assets/; }
location = /tracker/index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /srv/beagletrack/public/index.php;
    fastcgi_pass unix:/run/php/beagletrack.sock;
}
location ^~ /tracker/ { return 404; }
```

For a dedicated domain, use the same structure at `/` and make `/srv/beagletrack/public` its document root. Serve assets directly and send only `index.php` to PHP-FPM.
