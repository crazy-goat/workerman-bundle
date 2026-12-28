# Security

## Header Injection Protection

The `RequestConverter` applies security hardening when propagating HTTP headers from Workerman to Symfony:

### Header Names Containing Underscores

HTTP allows underscores in header names. But the CGI-style server bag of PHP cannot keep a dash and an underscore apart. Both `X-Forwarded-For` and `X-Forwarded_For` would otherwise become `HTTP_X_FORWARDED_FOR`. A trusted proxy can send the header with dashes. An attacker can then add the same header with underscores and choose the value that Symfony gets. The same collision can pass a proxy rule that removes a header such as `X-Internal-Admin`.

So the bundle drops every incoming header with `_` in its name, before it builds the Symfony server bag.
Each worker logs each dropped header name once, for up to 64 names. Then it writes one notice and logs no more names.
You can thus find clients that need such names, and an attacker cannot make the log grow without limit.
You cannot turn this off. Workerman is the front server, so it must do what you expect from nginx (`underscores_in_headers off`) and Apache.

This filter does not change headers with dashes. It also keeps the CGI names of `Content-Type`, `Content-Length` and `Content-MD5`.
For example, `Content-Type` still becomes `CONTENT_TYPE`, not `HTTP_CONTENT_TYPE`.

### Cookie Header (RFC 6265)

A request can have more than one `Cookie` header line.
The bundle joins them with `; `, as RFC 6265 requires, and not with the usual `, ` of HTTP.
This stops cookie smuggling, where a `,` in a cookie value looks like a separator.

**Before (vulnerable):**
```
Cookie: session=abc123
Cookie: token=xyz789
→ HTTP_COOKIE: "session=abc123, token=xyz789"
→ Cookies parsed as one cookie: session=abc123, token=xyz789
```

**After (hardened):**
```
Cookie: session=abc123
Cookie: token=xyz789
→ HTTP_COOKIE: "session=abc123; token=xyz789"
→ Cookies correctly parsed as two cookies: session=abc123, token=xyz789
```

### Cookie Value Decoding (PHP SAPI Parity)

The bundle decodes cookies in the same way as PHP itself.
`parseCookiesFromServerBag()` splits the joined header on `;`.
It splits each pair on the first `=`.
Then it decodes the value like `rawurldecode()`.
PHP-FPM does the same with `php_raw_url_decode()` when it fills `$_COOKIE`.
A `%XX` sequence becomes its byte.
A `+` in a value **stays** a `+` and does not become a space, unlike with `urldecode()`.
The bundle does not decode cookie names, and PHP does not either.

So a cookie that Symfony writes comes back with the same value.
`Cookie::__toString()` of Symfony encodes values with `rawurlencode()`.
Without this decoding, the application got base64 (`=`, `+`, `/`), a `:` or a non-ASCII byte in encoded form.
PHP-FPM gives the decoded value for the same header.

The decoding always runs **after** the split.
An encoded `%3B` in a value is data, not a separator.
So the fix for two `Cookie` headers above still works.
Do not remove this decoding, and do not move it before the split.

Known intentional deviations from `$_COOKIE`, kept for backwards compatibility:

- With two cookies of the same name, the bundle keeps the last value. PHP keeps the first.
- The bundle keeps names as they are. PHP changes ` ` and `.` to `_` and reads `name[key]` as an array.
- PHP keeps white space at the start and at the end of a value. The bundle keeps it at the start, but removes it at the end (`c=d ;` → `d`).
- PHP stops at `max_input_vars` cookies (default 1000), drops the rest and logs an E_WARNING. The bundle reads every pair. So a request with more than 1000 cookies shows all of them here.

### Duplicate Sensitive Headers

Duplicate `Host`, `Content-Length`, and `Authorization` headers are suspicious and may indicate request smuggling or header injection attacks. Only the first value of each is propagated to Symfony; subsequent values are silently discarded.

- **Host**: Prevents Host-header poisoning attacks
- **Content-Length**: Prevents request smuggling via conflicting Content-Length values
- **Authorization**: Prevents authorization header injection

### Control Character Rejection

The bundle rejects a header value with the bytes `\x00-\x08`, `\x0A-\x1F` or `\x7F`. It throws a `MalformedRequestException`.
It accepts TAB (`\x09`), because a header value can legally contain it.
The request handler answers `400 Bad Request`.
This protects against forged log lines and other attacks with bad header values.

This check does not cover response splitting.
Other checks protect the response headers.
The response writer of Workerman looks for CR and LF with `strpbrk()`, for the default `WorkermanResponse`.
The header builder of `StreamedResponseStrategy` does the same.
Both leave out an unsafe header.

### Request URI and Method Validation

The `RequestConverter` also validates:

- **URI**: Control characters in the request URI are rejected (defense against log forging and URI-based access bypass)
- **Method**: Only uppercase ASCII letters are allowed (stricter than RFC 7230 to minimise routing bypass attacks), with a maximum length of 32 characters

## Middleware Header Re-Injection (Trusted-Proxy Bypass)

The bundle has `Request::setHeader()` and its deprecated alias `withHeader()`.
A middleware uses them to change request headers, for example to add a token or to clean a value of the client.
Every middleware in the pipeline can call them.

### The risk

Some headers need trust: `X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host`, `X-Forwarded-Port`, `X-Forwarded-Ssl` and `Forwarded`.
They carry **network information from the client**, and later code uses it to find the origin of the request.
`Request::setTrustedProxies()` and `setTrustedHosts()` of Symfony stop untrusted clients from faking them.

`setHeader()` changes the request **after** the bundle has cleaned the headers.
So a middleware that writes these headers from untrusted input brings back the trusted-proxy bypass.
Know that these methods pass all earlier checks.
The bundle restores the headers after each request.
So the request cache of Workerman cannot give your changes to a later request with the same raw data.

### Recommended pattern

- **Run the trusted-proxy check last.** If you use `setTrustedProxies()` or `setTrustedHosts()`, run it **after** every middleware that calls `setHeader()` or `withHeader()`. The bundle does not enforce an order, so the author of the middleware must do it.
- **Limit who writes forwarding headers.** A middleware that knows your proxies can need to set `X-Forwarded-*`. Give this task to a few services that you checked, not to any middleware.
- **Do not trust values from a middleware.** Treat each header value as under the control of an attacker, unless the middleware promises otherwise.
- **Prefer `Request::setTrustedProxies()`** to writing `X-Forwarded-*` in a middleware. It is the standard Symfony way to name your proxies and the headers that you accept.

### When this matters

- **Reverse-proxy deployments** where the application sits behind nginx, HAProxy, or a cloud load balancer and uses `X-Forwarded-*` to reconstruct the client IP / scheme / host. See [Reverse proxy](reverse-proxy.md#trusted-proxies) for the settings.
- **Multi-tenant middleware pipelines** where third-party middleware is loaded dynamically and may not be fully audited.
- **Authentication and rate-limiting middleware** that branches on `X-Forwarded-For` to identify clients — a spoofed value here can bypass IP-based rate limits or impersonate other tenants.

## Trusted Host Enforcement

In a Host-header poisoning attack, the attacker chooses the `Host` header that the server gets.
This can change password-reset links, cache keys and routing in your application.

By default, the server accepts every `Host` header. To limit the host names, set `trusted_hosts`:

```yaml
workerman:
    trusted_hosts:
        - '^example\.com$'
        - '^api\.example\.com$'
```

Each entry is a regular expression without delimiters. Symfony adds the delimiters.
If the `Host` header matches no pattern, Symfony throws a `SuspiciousOperationException`, and the server answers 400.

### Interaction with Symfony's `framework.trusted_hosts`

If you also configure `framework.trusted_hosts` in Symfony, note that:

- `workerman.trusted_hosts` is enforced **inside the Workerman worker process**, before the Symfony kernel handles the request.
- If both are configured, the Workerman-level enforcement is sufficient — the Symfony-level setting is redundant but harmless.
- If you use PHP-FPM alongside Workerman workers, configure both independently.

### When this matters

Set `trusted_hosts` when your application builds full URLs from the `Host` header.
Examples are password-reset emails, webhook callbacks and OAuth redirects.
Without it, an attacker can send a fake `Host` header. Your application then builds URLs that point to the domain of the attacker.

## Static Files Protection

`StaticFilesMiddleware` serves files from a root directory. Register it as a service and add it to the `middlewares` list of the server.
It protects you from showing private files by mistake:

The middleware serves files only for `GET` and `HEAD` requests. The rules below apply to these two methods.
For other methods (`POST`, `PUT`, `DELETE`, ...), the middleware does not read the file. It passes the request to the application.
So `POST /.env` gets the answer of your application (usually 404 from the router), never the file.

### Built-in Denylist

The following are **always blocked** (requests return 404):

- **Dotfiles and dot-directories**: Any path component starting with `.` is rejected (e.g., `.env`, `.git/HEAD`, `.htaccess`, `.hidden/secret.txt`).
- **Editor backup files**: the middleware rejects a name that ends in `~` (vim and emacs backups, for example `index.php~`). It also rejects a name in `#...#` (emacs autosaves). It checks `#...#` in each part of the path. A normal URL cannot reach such a name, because `#` starts a fragment.
- **Source and executable extensions**: the middleware never serves `.php`, `.phar`, `.phtml`, `.phps` or `.inc` files. It checks every part of the extension between dots. So it also blocks `x.php.bak`, `x.php.txt` and `x.phar.gz`.
- **Credentials, dumps and logs**: `.sql`, `.log`, `.pem`, `.key`, `.crt`, `.sqlite`, `.sqlite3`, `.db` — also checked in every segment of a compound suffix.
- **Backup and deploy leftovers**: `.bak`, `.orig`, `.rej`, `.save`, `.swp`, `.swo`, `.tmp`, `.old`, `.dist`. The middleware blocks them only as the last extension of a file. A part in the middle (`app.dist.js`) or a directory name (`assets.dist/`) is allowed. The rules above and your allowlist still apply to the contents.
- **Known leak files**: the middleware blocks `composer.json`, `composer.lock` and `package.json`.
- **Server configuration files**: the middleware blocks `.htaccess` and `.htpasswd`.

### Extension Allowlist

To limit the file types, set an extension allowlist:

```yaml
# config/services.yaml
services:
    workerman.middleware.static_files:
        class: CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware
        arguments:
            $rootDirectory: '%kernel.project_dir%/public'
            $allowedExtensions:
                - 'css'
                - 'js'
                - 'png'
                - 'jpg'
                - 'jpeg'
                - 'gif'
                - 'webp'
                - 'svg'
                - 'woff'
                - 'woff2'
                - 'ico'
                - 'html'
                - 'json'
                - 'txt'
```

```yaml
# config/packages/workerman.yaml
workerman:
    servers:
        - name: 'Web'
          listen: 'http://0.0.0.0:80'
          middlewares:
              - workerman.middleware.static_files
```

With `$allowedExtensions`, the middleware serves only files with a listed extension. All others get 404 for `GET` and `HEAD`.
It does not serve files without an extension, also not names that end in a dot.
The denylist (dotfiles, `.php` and so on) always applies, also when a type is in your list.

> **Note:** The YAML key `servers[].static_files.allowed_extensions` belongs to the deprecated `serve_files` and `root_dir` options.
> It has **no effect** on a `StaticFilesMiddleware` that you register as a service, as above.
> Such a service reads its allowlist only from the constructor argument `$allowedExtensions`.
> If you set the key anyway, you only get the deprecation notice of the `static_files` node.
> `config:dump-reference` shows it, and Symfony emits the deprecation when it processes the config.

### Symlink Protection

By default, `StaticFilesMiddleware` does not serve a file that you reach through a symlink in the root directory (`$followSymlinks: false`).
So an attacker or a bad tool cannot expose outside files with a symlink in the public directory.

To follow symlinks, as older versions did, set `$followSymlinks: true`:

```yaml
# config/services.yaml
services:
    workerman.middleware.static_files:
        class: CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware
        arguments:
            $rootDirectory: '%kernel.project_dir%/public'
            $followSymlinks: true
```

```yaml
# config/packages/workerman.yaml
workerman:
    servers:
        - name: 'Web'
          listen: 'http://0.0.0.0:80'
          middlewares:
              - workerman.middleware.static_files
```

With `$followSymlinks: false` (default), one symlink in the path inside the root is enough.
The middleware then treats the file as missing and calls the next middleware.

With `$followSymlinks: true`, the middleware follows a symlink only when its target is inside the root.
It treats a symlink to a target outside the root as a missing file.

The middleware keeps the resolved path of a file in a cache for 60 seconds.
Before each answer from the cache, it looks for a symlink in this path under the root.
If there is one now, the middleware resolves the request again and applies the rules above.

Workerman reads the file by name later, when it sends the response.
The server does not detect a change between the check and this read.
Do not let users or programs that you do not trust create symlinks in the root.

The root directory must not be empty or `/`.

### Security Considerations

- **Keep `$rootDirectory` separate**: use a public directory only for public files, for example `%kernel.project_dir%/public`. Never use the project root, or a directory with `.env`, source code or VCS data.
- **Prefer the allowlist to the denylist**: without `$allowedExtensions`, the middleware serves everything that the denylist above does not block.
  This is safe for a directory with public files only. The denylist is the last defence, not a guarantee.
  Put only the types that your application serves into `$allowedExtensions`.
- **Keep symlinks off**: keep `$followSymlinks: false` (default), unless your public directory needs symlinks. This stops a symlink from showing a private file.
- **404 for blocked files**: for `GET` and `HEAD`, a blocked file gets 404, the same as a missing file. So an attacker cannot find out if it exists.
- **Compressed files**: with `$precompressed`, the middleware sends a `.br` or `.gz` file only when the plain file exists and passes all checks.
  The denylist applies to both files. The allowlist applies to the name of the plain file.
  For a compressed file that is a symlink, both lists apply to the target.
  See [Pre-compressed static files](middlewares.md#pre-compressed-static-files).
  Each encoding has its own `ETag`, so a bad or old cache entry of one encoding cannot serve another.

## X-Sendfile and X-Accel-Redirect

The [`x_sendfile` option](http-server.md#x-sendfile-and-x-accel-redirect) lets a response header name a file that the server sends.
A wrong configuration can send private files.

The server does these checks:

- The value is an absolute path without `..` and without control characters. Stream wrappers such as `phar://` do not work.
- Each worker resolves the `roots` when it starts. A symlink in the path of a root that moves later does not change the allowed files.
- The server resolves all symlinks. The result must be a readable regular file under one of the `roots`. A symlink that points out of the `roots` does not work.
- An empty value or more than one header gets `404`.

You must do these things:

- **Do not build the path from input of the user** without a check of your own. The `roots` limit the damage, but the user can read each file in them.
- **Check access in the controller.** Each response with this header can send each file in the `roots`.
- **Use a narrow directory as a root.** Do not use the project directory, `var/`, or a directory with `.env`, keys, sessions or cache files. The server has no denylist for this option, so it also sends dotfiles and `.php` files. The reason is that the application selects the file, not the URL, and a download of an uploaded `.php` file is a legitimate use. `/` is refused.
- **Do not let other users or programs create symlinks or hard links in a root.** The server checks the path and then opens the file. A change between these two steps is not detected. A hard link to a file outside of the roots looks like a file in the root.
- **Set `Content-Type` and `Content-Disposition`** for files that users upload. A `.html` or `.svg` file that the browser shows inline can run scripts.

Each root must exist when the server starts or restarts. If not, the command stops with an error.
If a root does not exist when a worker starts later, the worker sends no file from it.
A root that uses `%env()%` is also checked.
In a PHAR or binary, use a directory outside of the archive. A `phar://` root does not work.

### `BinaryFileResponse` and the `X-Sendfile-Type` request header

Symfony has its own hand-off, apart from the `x_sendfile` option.
It is on after a call of `BinaryFileResponse::trustXSendfileTypeHeader()`, with `framework.trust_x_sendfile_type_header: true`, or with the `SYMFONY_TRUST_X_SENDFILE_TYPE_HEADER` environment variable.
Then the `X-Sendfile-Type` request header tells Symfony to send the absolute path of the file in a response header, without the file.
The `x_sendfile` option is off by default, and the server then passes the request header to Symfony.

Each client can send this header. So turn this setting on only if both of these are true:

- A proxy in front of the server handles the `X-Sendfile` or `X-Accel-Redirect` response header, and clients cannot reach the server without it.
- The proxy sets `X-Sendfile-Type` and `X-Accel-Mapping` itself, or removes them. It must not pass on the values of the client. See [the proxy configuration](reverse-proxy.md#x-sendfile-type).

In all other cases, turn the setting off. The server then sends the file itself.
With `x_sendfile.enabled: true`, the server removes both request headers.

## Compression and BREACH

The BREACH attack reads a secret from a compressed HTTPS response.
It works when one response has a secret, for example a CSRF token.
The same response also has text that the attacker controls, for example a search term from the URL.
The attacker sends many requests and measures the size of the compressed responses.
TLS does not prevent this attack.

[`CompressionMiddleware`](middlewares.md#compression-middleware) is off by default. Before you enable it:

- Do not compress responses that have both a secret and input from the user. Remove their media type from `$types`, or send `Cache-Control: no-transform` with such a response.
- Or mask the secret differently in each response. The Symfony CSRF token manager already masks its tokens in this way.
- Keep CSRF protection and rate limits on.

The same risk exists when a reverse proxy compresses the response.

## PROXY Protocol

The [`proxy_protocol`](http-server.md#proxy-protocol) option takes the client address from the bytes of the connection.
Each host in `trusted_sources` can thus claim any client address, and the application, its rate limits and its allow lists believe it.
List only your load balancers, and block all other hosts with a firewall too.
The server checks the peer before it reads a byte, and reads the header only at the start of a connection.
The server allows a very wide range, for example `0.0.0.0/0`, `::/0` or `::ffff:0.0.0.0/96`.
It only logs a warning at `start` and `restart`. Each client in the range can then choose its address.
A connection that waits for its header uses a `max_connections` slot, and `connection_timeout` ends it.
With `connection_timeout: 0` it can stay open without limit, so do not combine `proxy_protocol` with it.
Do not set `trusted_proxies: REMOTE_ADDR` on such a server: `REMOTE_ADDR` is the address of the client, so this trusts the `X-Forwarded-*` headers of each client.

## Connection Timeouts (Slowloris Protection)

The HTTP server has timeouts that you can set. They protect against slowloris attacks.
In such an attack, a few clients use up the workers: they send data very slowly, or they keep connections open with no traffic.

### connection_timeout

The longest time, in seconds, to wait for a complete request (headers and body) on a new connection.
The same limit applies to later requests on a keep-alive connection. There, the time starts when the sweeper sees the first bytes of the new request.
If the client does not send the whole request in this time, the server closes the connection.
This stops an attacker who sends headers or body one byte at a time.

Default: `120` seconds.
One timer in each worker, the sweeper, checks the timeouts.
So a connection can stay open until the next check. The wait is at most about one quarter of the smallest timeout, and at least one second.
The sweeper counts in whole seconds, so it can also close a connection up to about one second *before* the exact time.
With `0`, the bundle never closes an incomplete request. If both timeouts are `0`, there is no sweeper.
We do not recommend `0`, because it removes the slowloris protection.

### keepalive_timeout

The longest time, in seconds, that a keep-alive connection stays open without traffic after a request.
If no new request arrives in this time, the server closes it.
So idle connections cannot use up a worker.

While the server still sends a response, for example a big file to a slow client, the timeout does not count the total time. It counts the time in which the server could send no bytes. The server can send more bytes only when the operating system has free space in the socket buffer. A client that reads slowly can thus leave a long gap between two writes, although it reads without a pause.

A connection that the server closed can still have data to send. If the server can send no bytes for one more timeout window, it destroys the connection. This frees the socket, the send buffer and the open file. If the applicable timeout is `0`, the other timeout sets the window. If both timeouts are `0`, there is no sweeper, so this never happens. A client that stops reading can then hold the socket, the send buffer and the open file until the worker stops. Do not set both timeouts to `0` on a public server. A very slow client can lose the end of a large response. A higher `keepalive_timeout` prevents this.

Default: `30` seconds. The same sweeper checks this timeout, not one timer for each connection.
With `0`, the bundle never closes idle keep-alive connections.

### body_size_cap (per-server)

Each server can have its own `body_size_cap`. It replaces the global `max_package_size` for that server.
So you can use a small limit for public servers and a bigger one for internal servers.

```yaml
workerman:
    max_package_size: 10485760  # 10 MB global default

    servers:
        - name: 'Api'
          listen: 'http://0.0.0.0:80'
          body_size_cap: 1048576  # 1 MB for this server (overrides global)

        - name: 'Upload'
          listen: 'http://0.0.0.0:8080'
          body_size_cap: 52428800  # 50 MB for file uploads
```

### Example Configuration

```yaml
workerman:
    connection_timeout: 60
    keepalive_timeout: 15

    servers:
        - name: 'Web'
          listen: 'http://0.0.0.0:80'
```

### Security Considerations

- **connection_timeout protects against slowloris**: without it, an attacker can open many connections, send data very slowly and hold the workers. A value of 30 to 120 seconds limits this.
- **keepalive_timeout limits idle connections**: idle keep-alive connections take worker slots. A short timeout, for example 15 to 30 seconds, frees them fast.
- **The timeouts do not limit a slow reader of a big response**: while bytes keep moving, the connection stays open.
  The server keeps the file handle and the send buffer. Use a reverse proxy to set a minimum download speed if you need one.
- **body_size_cap adds one more layer**: set a small limit on a server that expects small bodies, for example an API. This helps against too large bodies, also with a global `max_package_size`.
- **One sweeper for all connections**: each worker has one permanent timer, not one for each connection.
  So an event of one connection never adds or removes a timer.
  A slowloris attack on one connection affects others only through the interval of this timer.

## SSL Certificate and Key Validation

For an HTTPS server, `local_cert` and `local_pk` are the paths of the certificate file and the private key file:

```yaml
# config/packages/workerman.yaml
workerman:
    servers:
        - name: 'TLS webserver'
          listen: 'https://0.0.0.0:443'
          local_cert: '%kernel.project_dir%/config/tls/server.crt'
          local_pk: '%kernel.project_dir%/config/tls/server.key'
```

The server does not support WebSocket listeners (`ws://`, `wss://`) yet, so there is no `wss://` config. The [design note](websocket.md) records the decision.
Both files must exist, use the PEM format, and be readable for the server process.

> **Note:** **The server rejects a symlink for a certificate or key.** It then does not start and shows
> `SSL certificate path must not be a symlink: <path>` or `SSL private key path must not be a symlink: <path>`.
> Deploy the real files.

The server checks these paths before it gives them to the TLS context:

### Regular File Check

Both paths must point to **regular files**. The server rejects:

- **Directories**, with a clear error message.
- **FIFOs (named pipes)**.
- **Device files**, for example `/dev/zero` or `/dev/random`.

So an attacker or a wrong config cannot make TLS read a device file without end, or hang on a FIFO.

### Symlink Protection

The server **rejects** a certificate or key path that is a symlink. This prevents:

- **File disclosure**: an attacker who controls a tool or the deploy process cannot point the certificate or key to another file.
- **Wrong credentials**: a symlink that changes at run time would load other files than you expect.

### Error Messages

- `SSL certificate path must not be a symlink: <path>`
- `SSL private key path must not be a symlink: <path>`
- `SSL certificate path must be a regular file: <path>`
- `SSL private key path must be a regular file: <path>`

The server also runs `is_readable()`. It finds missing files and wrong permissions.

### OpenSSL Check

The start also gives the certificate, the key, the passphrase and `ciphers` to OpenSSL through a local socket.
OpenSSL can refuse them, for example an RSA key with 1024 bits at security level 2.
Each TLS handshake would then fail, so the server does not start:

```text
OpenSSL refuses the SSL certificate or private key, so each TLS handshake would fail: server.crt and server.key: ... ee key too small
```

The security level depends on the OpenSSL version and on the system.
`@SECLEVEL=` in `ssl_options.ciphers` changes it.
The check does not do a full handshake, so it does not find a problem that depends on the client.

## More TLS Options

`ssl_options` adds options to the TLS context of an `https://` server.
Only the keys in the table are allowed. Another key is a configuration error.
`local_cert` and `local_pk` stay outside of the map.

```yaml
# config/packages/workerman.yaml
workerman:
    servers:
        - name: 'Internal API'
          listen: 'https://0.0.0.0:8443'
          local_cert: '%kernel.project_dir%/config/tls/server.crt' # the certificate, then the intermediates
          local_pk: '%kernel.project_dir%/config/tls/server.key'
          ssl_options:
              passphrase: '%env(TLS_KEY_PASSPHRASE)%'
              cafile: '%kernel.project_dir%/config/tls/client-ca.pem'
              verify_peer: true
              crypto_method: 'TLSv1.2'
              ciphers: 'ECDHE+AESGCM:ECDHE+CHACHA20'
```

| Key | Type | What it does |
|-----|------|--------------|
| `passphrase` | string | Opens an encrypted `local_pk`. A missing or wrong value stops the start. |
| `cafile` | string | A PEM file with CA certificates. See [client certificates](#client-certificates). |
| `verify_peer` | bool | `true` requires a client certificate. It needs `cafile`. |
| `crypto_method` | `TLSv1.2` or `TLSv1.3` | The minimum TLS version. The server refuses older clients. Without it, the OpenSSL configuration of the system decides. |
| `ciphers` | string | An [OpenSSL cipher list](https://docs.openssl.org/master/man1/openssl-ciphers/) for TLS 1.2 and older. It does not change the TLS 1.3 cipher suites. A list that OpenSSL rejects stops the start. `@SECLEVEL=0` in the list can turn TLS 1.0 and 1.1 on again, so set `crypto_method` then. |
| `disable_compression` | bool | Has no effect in practice: OpenSSL 1.1 and newer never compress. |

The server checks `ssl_options` before it starts, and before `restart` stops the old server.
The check of `ciphers` opens one local socket on `127.0.0.1`.
If the system refuses this socket, the server starts without the check and writes a `[WARN]` line to the PHP error log.
A wrong list then refuses every TLS 1.2 client.
It does not check that your certificate fits the cipher list. For example, a list with only `ECDSA` suites and an RSA certificate refuses every TLS 1.2 client.

A server that does not use `https://` ignores `ssl_options`. `start` and `restart` then write a warning to the log file.

An empty string turns a string option off. `verify_peer` and `disable_compression` need a boolean, so write `'%env(bool:NAME)%'`.

### Client certificates

With `verify_peer: true`, the server closes the connection before it reads a request when the client:

- sends no certificate,
- sends a certificate that no CA of `cafile` signed,
- sends an expired certificate, or a certificate that does not allow client authentication.

With TLS 1.3, the client can finish its side of the handshake before it sees that the server closed the connection.

> **Warning:** `cafile` without `verify_peer: true` does **not** protect the server. A client without a certificate still gets an answer.

Know these limits before you use client certificates:

- **Every** certificate that a CA of `cafile` signed is accepted. A certificate without the "extended key usage" extension is also accepted. Use a CA that signs only your clients.
- Your application cannot see which client connected. The server does not pass the client certificate to the request.
- There is no revocation check (CRL or OCSP). To block a client, replace the CA and issue new certificates.
- If an intermediate CA signs the clients, the server needs that certificate. The client can send it, or `cafile` can hold it. `cafile` always needs the root.

### File permissions and replacement

The workers read `cafile`, `local_cert` and `local_pk` again at each handshake, as the [`user`](configuration.md) of the server.
So these files must be readable by that user.
When root starts the server, the start fails if that user cannot read one of them.

**Nothing checks these files after the start**, and `reload` does not check them.
A new file takes effect at the next handshake. So a `cafile` with more CAs trusts more clients at once.
A broken or unreadable file makes every handshake fail, and the server continues to run.

Replace a file in this way:

1. Write the new file in the same directory, with the owner and the mode of the old file.
2. Check the new file, for example `openssl x509 -in new.pem -noout -subject -enddate`.
3. Rename it over the old file (`mv new.pem client-ca.pem`). A rename is atomic. Do not use a symbolic link.
4. Connect to the server and check the answer, for example with `openssl s_client -connect host:8443`.

A certificate and its key are two files. Handshakes between the two renames fail.
If a new key is encrypted, `passphrase` must open it. Restart the server to change the passphrase.

### Where the passphrase is stored

Use `%env()%`. The value then stays out of the YAML file and out of the compiled container.
The bundle writes the resolved value to `var/cache/<env>/workerman/config.cache.php`.
The file has the mode `0600`. Protect it like the private key.

A literal value in the YAML file also goes into the compiled container files in `var/cache/<env>/`, which other users can usually read.
`bin/console debug:config workerman --resolve-env` prints the value.

## Unix Socket Directory

When root starts the server with an `http+unix://` listener, root removes the old socket file, creates the
new one and changes its owner and group. A user who can rename a directory in the path can redirect these
actions to another place.

So use a socket directory that only root can write, and keep each parent directory the same. For example,
create `/run/app` as `root:root` with mode `0755`. Root gives the socket to the workers, so they need no
write access to the directory.

The server does not refuse other directories, because many setups give `/run/app` to the worker user.
It writes a `[WARN]` line to the log at start if the path has one of these:

- a directory that another user owns,
- a directory that the group (other than `root`) or everybody can write, without the sticky bit,
- a symlink that root does not own.

A sticky directory of root, such as the system temporary directory, gives no warning.

## PHAR Exclude Patterns (ReDoS Protection)

`build.exclude_patterns` are your own PCRE regular expressions.
`workerman:build:phar` applies them to every file path.
A bad pattern such as `(a+)+` can backtrack without end and hang the build.
Two layers prevent that:

- **Check before the build**: a pattern with nested quantifiers, or one that PCRE cannot compile,
  fails with `InvalidArgumentException` before the build reads the source files.
- **Limits during the match**: the build sets fixed PCRE backtrack and recursion limits, and restores the old values later.
  A pattern that hits a limit stops the build with an error that names the pattern and the path.

The risk is a mistake of the person who writes the build config, not an attack from outside.
For details and safe patterns, see
[build-packaging.md](build-packaging.md).

## SFX Download Protection (Zip-Slip)

`SfxDownloader` downloads and unpacks `phpmicro.sfx` from HTTPS mirrors.
Before it unpacks a ZIP file, it checks each entry name against path traversal (zip-slip):

- **Backslashes**: it rejects an entry name with a backslash (`\`).
- **Absolute paths**: it rejects a name that starts with `/` or a Windows drive letter (`C:\`).
- **Path traversal**: it rejects a name that still has a `..` part after it cleans the path.
- **Stay in the target directory**: it unpacks one entry at a time, and each target must stay inside the target directory.
  It takes the deepest directory of the target path that already exists, resolves it with `realpath()` and compares it.
  So `sub/evil.bin` cannot leave through an existing symlink `sub` that points outside. The name rules alone cannot see this.
  Every unpacked entry passes the name rules and this check.

`ZipArchive::extractTo()` writes a symlink entry as a normal file, so an archive cannot create a symlink.
The directory check protects against symlinks that already exist.

If an entry fails a check, the build stops with a `\RuntimeException`.

## SFX Download Protection (Redirect Scheme)

The bundle follows redirects of an SFX download itself.
It sets `follow_location: 0` in **every** mode, so the `http` wrapper of PHP never follows a redirect.
The bundle checks each step before it follows it:

- It **blocks a redirect from HTTPS to HTTP** with an error.
- It **blocks a redirect to another scheme** (`file://`, `php://`, `ftp://`, ...) with an error, from any scheme.
- It follows redirects between HTTP and HTTPS URLs, also from HTTP to HTTPS, at most 5 times. Then it stops with an error.
- It rejects a target that it cannot resolve against the base URL.

These rules also apply with `--insecure` or `build.sfx.allow_insecure: true`.
This setting turns off only the TLS peer check (`verify_peer` and `verify_peer_name`).
A checksum does not change the rules either.

A download also has a maximum size (256 MiB by default).
A larger response stops the download and removes the partial file.
So a bad mirror cannot fill your disk.

## Status File TOCTOU Protection

`ServerManager` reads and removes the status and connections files that the master process writes (`SIGIOT` and `SIGIO`).
A read and then a delete is a TOCTOU risk (time of check, time of use).
A local attacker or another process can swap the file between the two steps, so that the delete hits another path.

### Defence

The `consumeFile()` method uses an **atomic rename-before-read** pattern:

1. It renames the file at `$path` to a unique temporary name in the same directory. `rename()` is atomic on one file system.
2. Now `$path` does not exist. A symlink swap at the old path cannot change the next read or delete.
3. It reads the content from the temporary file.
4. It deletes the temporary file. Our own `rename()` made this name, so nobody can swap it.
5. It reports a failed delete to the PSR-3 logger, and does not hide it with `@`.

### When this matters

- **Multi-user hosts**: an attacker who can write the runtime directory, or a bad process next to the server, cannot point the `unlink()` to another file.
- **Shared runtime directories**: with more services or users in one directory, the TOCTOU risk is bigger.

### Verification

- The `testConsumeFileRemovesOriginalInodeAfterRename` test verifies that after `consumeFile()`, a new file at the original path has a different inode.
- The `testConsumeFileCreatesNoOrphanedTempFiles` test verifies cleanup.
- The `testConsumeFileReturnsContentAndRemovesTempFile` test verifies normal operation.

## Runtime Directory Permissions

The server creates the runtime directories (PID file, log files, stdout file) with mode `0700`, for the owner only.
So other users cannot read PID files and status files.

### When this matters

- **Multi-user hosts**: shared CI runners, or containers with several service accounts. There, one user must not read the files of another user.
- **PID file**: an attacker who can read it learns which process to send signals to.
- **Status files**: they show the internal state of the processes. Other users must not see it.

### Behaviour

- The server creates a missing runtime directory with mode `0700`.
- It does not change the mode of a directory that exists. If you create it yourself, give it narrow permissions.
- To verify permissions on a running system:
  ```bash
  stat -c '%a %n' var/run/ var/log/
  ```

## Root Start and Runtime Files

Root writes the PID, fingerprint, stdout, log and status files.
When a user other than root can change the directory of such a file, root does not write it with its own rights.
The server then uses the rights of the `user` from the config, or of the owner of the directory.
So a symlink or a hard link in that directory cannot lead to a file that this account cannot write.

What this means:

- The files get the owner of that account, not `root`.
- The server replaces a file of an earlier start that the account cannot write with a copy that it can write.
- The server removes a symlink that the account cannot write through, and a named pipe. A symlink that `root` owns stays.
- A directory that `root` owns in a tree of the `user` gets that user as its owner.
- A symlink that another user owns cannot lead to a directory that only `root` can change. Run `chown -h root:root` on such a symlink.
- If the server cannot use the PID, log or stdout file, `start` and `restart` stop with an error. No daemon starts, and a `restart` does not stop the running server.

The server does not make these files world-writable, also not in daemon mode.
It removes the write permission of other users from a file of an earlier start.
When `root` starts the server with a `user`, the group of that user can write the status, stdout and log files.
The workers add to these files.
For the log file, the server changes the group and the mode only of a file of the user `root` and the group `root`.
It does this at the start and after each line that `root` writes, so also after a cut.
A file with another group stays as it is.

At `start` and `restart`, the server also prepares the directory of `log_file`:

- A missing directory that the server creates gets the `user` as its owner.
  When this directory also holds `pid_file`, the server only adds search (`x`) permission.
  The `user` can change and delete the log in a directory that the server gave to it.
  If you need a log that the workers cannot change, create the directory as `root`, or send the log to another system.
- For a directory that exists, the `user` needs search permission for it and for each of its parents.
  Without write permission, only `root` can cut the log, so the file can grow beyond `log_file_max_size`.
  Workers that run when `root` cuts the file can lose a line.

When the workers cannot write to the log, `start` writes a `[WARN]` line into it.
An existing directory of an earlier version can have the mode `0700` and the owner `root`.
Then run `chown <user> <directory>`.

Keep these limits in mind:

- The account must be able to reach the directory. Each parent directory needs the `x` permission for it.
- In a sticky directory (mode `1777`), an account cannot replace a file of another user. Do not put the files of the server there.
- The server treats the group `root` like the user `root`. Do not put the `user` from the config into the group `root`.
- When the workers run as `root` (no `user`), do not give another user the `var/` directory or one of its parents. Set `user` and `group`.
- This protection covers only the files of the server. For the PHP files in the cache, see [Root Start and the Cache](#root-start-and-the-cache).

When another user can change the directory of `pid_file`, `root` does not trust the PID in that file alone.
On Linux, `stop`, `reload`, `status` and the other commands then also look at the process.
It must have the title of a Workerman master, or it must be PHP with the argument `start` or `restart`.
If not, the command says that it cannot verify the master, and sends no signal.
This check does not tell two Workerman servers on one host apart: a changed PID file can still name another server.
The best protection is a directory for `pid_file` that only `root` can change, for example `/run/my-app/`.

`root` creates a missing runtime directory with the rights of the account that can change its parent directory.

`restart -d --zero-downtime` sends signals to processes that it learns from the files next to `pid_file`.
So the command refuses when `root` runs the server and another user can change that directory.
The server then does not use `<pid_file>.handover` or its lock file.
Start the server as that user instead.
You can also put `pid_file` into a directory that only `root` can change.

### Scheduled tasks and a directory that only root can change

The scheduler runs as the `user` and writes files for its tasks next to `pid_file`.
When only `root` can write there, `start` and `restart` prepare the subdirectory `workerman.scheduler` for the `user`.
The scheduler then keeps its task files in that subdirectory.

- `root` makes the directory, gives it to the `user` and adds the search permission to its parent.
- `root` sets the mode of an existing directory to `0700`. When other users could write to it, its content is removed.
- `root` does not follow a link at that name. It writes a `[WARN]` line, and the tasks do not run.
- `root` does not read the files in the subdirectory. It only removes the `.immediate` entries at a start, and does not follow links.

Requirement: only `root` can change the directory of `pid_file` and each of its parents.
For example, use `/run/my-app/`.
When another user can change the directory and the `user` cannot write to it, `start` writes a `[WARN]` line, and the tasks do not run.

When `workerman.scheduler` belongs to another user, `start` writes a `[WARN]` line, and the tasks do not run.
This happens after a change of `user`. Stop the server, remove the directory and start the server.
Servers with different users need different directories for `pid_file`.

In all other layouts, the task files stay next to `pid_file`.
The same rule for mode `0700` applies to the `restart/` directory of the restart delay.

For a root start, keep `var/cache` owned by `root`, and warm up the cache as `root`.
When the `user` cannot write the directory of the route cache, and that cache is missing, `start` and `restart` stop with an error.
With debug on, an out-of-date route cache also stops them.
Give the `user` only the directories that the application writes, for example `var/log` and `var/run`.
If the application writes its own cache files, give them a directory outside the compiled container.
Where you can, do not start as `root`: use a port of 1024 or higher behind a reverse proxy.

## Root Start and the Cache

The compiled container and the config cache are PHP files. When `root` runs the server or a command, these files run as `root`.
So when `root` runs the server, only `root` may be able to change the cache directory, the container files in it and each directory above it.

- With debug off, `start` and `restart` stop with an error when another user can change one of these. A front controller such as `index.php`, a PHAR and a binary do this for each command.
- With debug on, they only write a `[WARN]` line.
- `bin/console workerman:server` does not check the cache for `stop`, `reload` and `status`, so you can always stop a server.
- The check covers the cache directory and the build directory of the kernel. A PHAR and a binary also check `APP_CACHE_DIR`, `APP_BUILD_DIR` and their directory of the environment before they load the container.
- A console command loads the container of the application before the bundle can check it. So the check finds a wrong setup, but it cannot replace correct permissions.

To fix the error, do one of these:

1. Start the server as the user that owns the files. This is the best option. Use a port of 1024 or higher.
2. Make `root` the owner of the project and of the cache, and warm up the cache as `root`. For an old cache, use `chown -R`. Give the `user` only the directories that the application writes, for example `var/log` and `var/run`.
3. For a PHAR in a directory of another user, set `APP_CACHE_DIR` to a directory that only `root` can change.

If you trust each user that can change the directory, set `WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE=1`.
The server then writes a `[WARN]` line and starts. See [Guard downgrade](#guard-downgrade-explicit-opt-out).

## Config Cache File Protection

The cache warmup writes your config to a PHP file, `{cacheDir}/workerman/config.cache.php`.
`ConfigLoader` loads it with `require` when the server starts.

### Trust Requirement

PHP runs this file as code. So an attacker who can write the cache directory can run any code.
Like Symfony, the bundle expects that **users you do not trust cannot write the cache directory**.

### Permission Validation

To catch a wrong setup, the bundle checks the cache file **and its directory** before it loads the file:

- **Directory write check**: if everybody can write the cache directory (`o+w`), the bundle **refuses** to load.
  To replace the cache file you need write permission on the directory, not on the file.
  So the directory is the main thing to check.
- **Directory group check**: if a group can write the directory (`g+w`), the process must be in that group.
  It can be the effective group or a supplementary group. If not, the bundle **refuses** to load.
  For example, `0770` with `chgrp` to the webserver group is fine.
- **Owner check**: if the effective user of the process does not own the cache file, the bundle **refuses** to load.
  A file that another user can replace has that user as owner.
- **World-writable file check**: the bundle also **refuses** a cache file that everybody can write.
- **Unreadable metadata**: if the bundle cannot read the metadata of the file or directory, it **warns** with the path and loads the file.
  It uses the PSR-3 logger, or `error_log()` without a logger. So the check fails loudly, not silently.
  It uses `error_log()` and not `trigger_error`, so an error handler that throws cannot stop the start.
  One example of such a handler is the `DebugErrorHandler` of Symfony.
  This branch is a safety net, and you rarely reach it.
  `loadFromCache()` calls `is_file($cachePath)` first.
  On POSIX, this needs search (`x`) permission on the directory and all its parents.
  So when `is_file()` is `true`, the four metadata reads also work.
  They are `fileperms` and `filegroup` of the directory, and `fileperms` and `fileowner` of the file.
  The warning appears only when the file disappears between the two steps.
  It can also appear on file systems with ACLs or extended attributes.
- **A directory that cannot be searched**: without `x` permission, `stat()` on a path inside fails with `EACCES`.
  Then `is_file()` returns `false`, and the bundle calls `loadFresh()`.
  At a normal server start there is no config in memory, so you get a `LogicException` ("Configuration not available").
  A process that set the config itself, such as the cache warmup, uses that config.
- **Scope**: the checks cover POSIX owner and permission bits only. They do not cover ACLs, extended attributes,
  or file systems without POSIX permissions.
- **Same user**: the user who writes the cache file must be the user who loads it.
  Warm up the cache as the runtime user, or `chown` the file to that user afterwards.
  If not, the first process (`Runner::run()`, before any fork) throws a `RuntimeException` with both user IDs.
  With the opt-out below, it only warns (see [Guard downgrade](#guard-downgrade-explicit-opt-out)).

### When this matters

- **Shared systems**: shared hosting or CI runners where other users can reach the cache directory.
- **Container image builds**: you warm the cache as `root` in the Docker build, and the server runs as `USER www-data`.
  The owner check then fails, and the server does not start. This is the most common setup.
  See [Containerised deployments (Docker)](#containerised-deployments-docker) below.
  If you cannot change the owner or warm the cache again, see [Guard downgrade](#guard-downgrade-explicit-opt-out).
- **Containers**: a wide `umask` (for example `umask 0000`) can create cache files and directories that everybody can write.
- **Development**: developers with `umask 0000`, or cache directories with mode `0777`.

### Remediation

Give the cache directory narrow permissions:

```bash
chmod 0700 var/cache/<env>/workerman/
```

If the web server user and the CLI user are different, use a shared group:

```bash
chmod 0750 var/cache/<env>/workerman/
chgrp <webserver-group> var/cache/<env>/workerman/
```

`<env>` is the Symfony environment, for example `prod`.
The check looks at the directory that *holds* the cache file, `var/cache/<env>/workerman/`.
So set the permissions there, not on `var/cache/`, and for each environment that you deploy.

The runtime user must also **own** the cache file (see the owner check above).
So the server refuses a cache that another user warmed.
An example is a deploy script as `root`, and a server as `www-data`.
Warm up as the runtime user:

```bash
sudo -u <runtime-user> bin/console cache:warmup
```

or change the owner of the cache directory after the warmup. The `workerman` directory has mode 0700, so the file alone is not enough:

```bash
chown -R <runtime-user> var/cache/<env>
```

Some deployments can do neither, for example managed build systems, image builders without `sudo` or frozen base images.
For them, the bundle has a downgrade that you turn on yourself: see [Guard downgrade](#guard-downgrade-explicit-opt-out) below.

### Containerised deployments (Docker)

The step-by-step guide for the runtime user is in [Deployment](deployment.md#config-cache-and-the-runtime-user).

The most common way to fail the owner check is this Docker setup.
The image warms the cache at build time, and the server runs as another user:

```dockerfile
# Broken: cache warmed as root, server runs as www-data
FROM php:8.3-cli
COPY . /app
WORKDIR /app
RUN bin/console cache:warmup
USER www-data
STOPSIGNAL SIGQUIT
CMD ["bin/console", "workerman:server", "start"]
```

`cache:warmup` runs as `root`, so UID 0 owns `var/cache/<env>/workerman/config.cache.php`.
The container later starts the server as `www-data`.
`ConfigLoader` then refuses the file. The first process stops with a `RuntimeException` before any fork, and nothing starts.

The fix is to warm up as the runtime user, or to change the owner of the whole `var` directory after the warm-up.
A tested Dockerfile is in [Deployment](deployment.md#docker).

The same applies each time the deploy user and the runtime user are different.
This includes deploy scripts, CI jobs and `sudo`.
Warm up as the runtime user, or change the owner afterwards.

### Guard downgrade (explicit opt-out)

Some environments **cannot** fix this. A managed build system can warm the cache as another user with no way to change the owner.
An image builder can lack `sudo`. A frozen base image can warm the cache before a later owner change.
You can turn the refusals off there. This **lowers security**, and it is right only when you trust the cache directory:

```bash
WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE=1 bin/console workerman:server start
```

The bundle reads the variable from `$_SERVER`, `$_ENV` or `getenv()` of the starting process.
So it works with the console, the launcher, the runtime and PHAR or binary builds.
Only `1`, `true`, `on` or `yes` turns the downgrade on. Letter case and white space do not matter.
Without the variable, or with any other value, the checks stay strict.
Examples are an empty value, `0`, `false`, `no`, `off` or the typo `ture`.
So a typing mistake never turns the protection off.

**With the opt-out**, the check of [Root Start and the Cache](#root-start-and-the-cache) and the four refusal checks do not stop the start.
They are: everybody can write the directory, a foreign group can write it, another user owns the file, or everybody can write the file.
Each check writes a warning instead, with the user ID or the permission problem.
It uses the PSR-3 logger, or `error_log()` without a logger. Then the server loads the file.
So you still see every problem at start.

**Without the opt-out**, all four checks refuse to load, with the error messages above.
Strict mode is the default, so existing users see no change.

**Why this matters**: PHP runs the cache file with `require` at start.
A user who can write the cache directory can replace the file and run any code as the runtime user.
Use the opt-out only when you really trust the directory.
An example is a container from your own pipeline, mounted read-only, that no other user can write.
It does **not** make a directory that everybody can write safe. It only stops the refusal.

The project decision DEC-006 (`docs/helpers/decisions.md`) says: "Do not loosen these without an explicit, documented reason".
So the downgrade has a name, you must set it, and the start log shows each check that it weakens.

## SFX Checksum Requirement

A build that downloads the SFX file **fails** without a SHA-256 checksum, unless you pass `--unsafe-no-checksum`.
This protects the download by default:

- `--sfx-checksum=HASH` or config `build.sfx.sha256` → the build checks the file against the checksum
  directly after the download, **before** it unpacks it
- `--unsafe-no-checksum` → no verification (not recommended)
- Neither → build aborts with an error

## Master Process Fingerprint (PID File Hardening)

`ServerManager` finds the master process before it sends a signal (SIGINT, SIGQUIT, SIGUSR1, SIGUSR2, SIGIOT, SIGIO).
Older versions only looked for the text `WorkerMan` in `/proc/$pid/cmdline`, with `str_contains()`.
Any process with that word in its command line matched, for example another program or a build tool.
`SIGKILL` could then hit the wrong process and stop another service.

A later version also accepted the text `php`, so the check matched **every** PHP process.
That included `php-fpm` children, `composer`, cron scripts and the asking process itself.
We removed this again (issue #584). [Fallback Behaviour](#fallback-behaviour) describes the check of today.

### Defence

`ServerManager` writes a **fingerprint file** alongside the PID file (`<pid_file>.fingerprint`). The fingerprint records:

- **PID**: the process ID of the master
- **Start time**: clock ticks since boot, from field 22 of `/proc/$pid/stat`. **Linux only**: without `/proc`, the value is `0` and the server skips this check.
- **UID**: the Unix user ID of the master process

Before it sends a signal, `ProcessInspector` reads the fingerprint. The process must match **all three** fields:

1. **PID match**: the candidate PID equals the recorded PID
2. **UID match**: the candidate process is owned by the same Unix user
3. **Start time match**: the candidate process has the same start time as the recorded fingerprint (Linux only)

The start time check is the best protection against a reused PID.
If the old master died and another process got its PID, the new process has another start time, and the server rejects it.

**Foreground mode**: `ServerManager` writes the fingerprint before the runner starts, because the CLI process becomes the master.

**Daemon mode**: `Worker::daemonize()` forks two times and the first process ends, so its PID is not the master PID.
The bundle runs Workerman through `MasterWorker`, a subclass of `Workerman\Worker`.
It writes the fingerprint from **inside the real master process**, right after `saveMasterPid()` writes the PID file.
So the fingerprint has the correct PID in every mode (issue #584).
Until the master has started, `ProcessInspector` sends no signal to a PID that it cannot check.

### Fallback Behaviour

The fingerprint file can be missing, after an upgrade from an old version or after a failed write.
Then `ProcessInspector` checks the command line for the title of the master process, `WorkerMan: master process ...`.
It needs that exact title. It **rejects** a process whose command line only contains "php", or "WorkerMan" in another place.

**It depends on your PHP build**: `cli_set_process_title()` changes the argv memory.
Most builds show the new title in `/proc/$pid/cmdline`, but some PHP >= 8.5 builds keep the old argv.
On those builds, the check can also reject the *real* master without a fingerprint. The command then says "not running".
Every start writes a fingerprint, also in daemon mode, so one restart after an upgrade fixes this.
The bundle prefers to send no signal over a signal to the wrong process.

The check is **fail-closed**. Sometimes the bundle cannot read the command line, for example with `hidepid` or without `/proc`.
Then `isMasterRunning()` logs a warning and returns `false`, and the bundle sends no signal.
Older versions returned `true` here and sent the signal (issue #584).

### Operator impact

You do not notice this in normal use, because every start writes the fingerprint.
Three cases show it:

- **Upgrade with a running master.** Versions before 0.25.0 wrote no fingerprint file.
  If you upgrade while such a master runs, `stop`, `reload` and `status` can only check the command line.
  That check fails with the PHP >= 8.5 argv behaviour, without a readable `/proc`, and always outside Linux.
  So stop the server **before** the upgrade.
  If you already upgraded, stop the old master by hand and start the new version once.
  See [UPGRADE.md](../UPGRADE.md#upgrading-to-025).
- **Other systems than Linux.** The command line check works only on Linux.
  Without a fingerprint file, every control command says "Workerman is not running.", also when the server runs.
  On macOS and BSD, the fingerprint is the only check (PID and UID).
  So do not delete `<pid_file>.fingerprint` by hand, and run the console as the user that started the server.
  The bundle does **not** use `ps -o comm=` on purpose.
  It cannot read the title of another user, and a looser match would open the hole of issue #584 again.
- **Right after a daemon start.** `start -d` returns before the master has written its PID file.
  The fingerprint appears a moment later, in `MasterWorker::saveMasterPid()`.
  A `stop`, `reload` or `status` in that moment can say "Workerman is not running" (no PID file yet).
  It can also say "Cannot verify master process \<pid\>" (PID file, but no fingerprint yet).
  Wait for `<pid_file>.fingerprint`, then try again.

### When this matters

- **Multi-user hosts**: shared CI runners or containers with several service accounts. There, an attacker can start a process with "WorkerMan" in its command line.
- **Shared runtime directories**: if several services or users share the PID directory, an attacker can write a fake PID file for another process.
- **PID reuse**: a master can die without a clean `stop()`, for example after an OOM kill, `SIGKILL` or a reboot that keeps the PID file.
  Another process can then get its PID.
  The start time check rejects that process. Without a fingerprint, the title check rejects it.

### Verification

- `testDaemonModeWritesMasterFingerprint` (`tests/WorkermanCommandTest.php`) checks that `start -d` writes a fingerprint for the real master PID (issue #584).
- `testStopWithStalePidFileDoesNotSignalForeignProcess` (same file) runs `stop` with an old PID file that points to a normal PHP process. It checks that the bundle sends no signal (issue #584).
- `testIsRunningUsesFingerprintWhenAvailable` (`tests/ServerManagerTest.php`): `isRunning()` returns true when the fingerprint matches the PID in the file.
- `testIsRunningRejectsUnrelatedProcessWithFingerprint` (same file): `isRunning()` returns false when the two PIDs differ.
- `testIsRunningWithoutFingerprintRejectsPlainPhpProcess` and `testIsRunningWithoutFingerprintAcceptsMasterTitleProcess` (same file) check the title rule.
  It rejects a normal PHP process and accepts the `WorkerMan: master process` title (issue #584).
- Four tests in the same file check that no signal path sends a signal when the check fails (issue #584):
  `testStopRefusesToSignalPlainPhpProcessWithoutFingerprint`, `testReloadRefusesToSignalPlainPhpProcessWithoutFingerprint`,
  `testGetStatusRefusesToSignalPlainPhpProcessWithoutFingerprint` and `testGetConnectionsRefusesToSignalPlainPhpProcessWithoutFingerprint`.
- `testKillOrphanedIntermediateForkWithFingerprintDoesNotKillUnrelatedProcess` (`tests/ProcessInspectorTest.php`): `killOrphanedIntermediateFork()` does not kill a process whose PID does not match.

## Composer Audit Advisory Suppression Policy

`composer.json` sets `audit.block-insecure: true`, so Composer does not install packages with known security problems.
The `audit.ignore` list is **empty on purpose**. No Composer security advisory is hidden.

### Why the ignore list is empty

A hidden advisory hides a real risk.
`audit.ignore` is global. It hides an advisory for `require` (production) and for `require-dev` (development).
A production dependency can later pull in the same package.
Then nobody sees the warning, and production users get a known vulnerability.

### How dev-only advisories are handled

The project does **not** hide advisories of `require-dev` packages, such as PHPUnit or development-only Symfony components.
CI and production audits run `composer audit --no-dev` instead. It skips all `require-dev` packages. This means:

- Advisories of development packages do not block CI or production installs.
- No global rule hides an advisory of a production package.
- `audit.ignore` stays empty, so a full local `composer audit` shows every advisory.

### Historical context

`audit.ignore` had three advisory IDs before: `PKSA-d1rr-z8zb-qnm7`, `PKSA-py8y-z9q7-q197` and `PKSA-xf5h-y6vg-qj98`.
They concerned packages that only `require-dev` used: `phpunit/phpunit` and `symfony/runtime` in development versions.
We hid them to keep CI green while there was no patch.
We checked that each package was for development only, removed the entries and used `--no-dev` instead.

### Policy for future suppressions

If you must hide an advisory for a time:

1. **Check the scope**: run `composer why <package>`. Only `require-dev` must use the package.
   If `require` uses it, do not hide the advisory. Update the dependency.
2. **Write down why**: add an entry to this section of `docs/security.md`.
   Give the advisory ID, the package, the CVE or link, the `composer why` output and the date.
3. **Remove it soon**: delete the `audit.ignore` entry when the package has a patched version.
4. **Prefer `--no-dev`**: for an advisory of a development package, use `--no-dev` and hide nothing.

### Verification

- `testAuditIgnoreListIsEmpty` (`tests/ComposerConfigTest.php`) checks that `audit.ignore` is an empty array.
  So nobody adds a hidden advisory by mistake.
- `testComposerAuditNoDevIsClean` (same file) runs `composer audit --format=json --no-dev`.
  It checks that the production packages have no advisory.
- `testComposerAuditProducesValidJson` (`tests/ComposerAuditE2ETest.php`) checks that the audit command runs and gives valid JSON.
