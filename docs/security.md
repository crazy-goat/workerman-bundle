# Security

## Header Injection Protection

The `RequestConverter` applies security hardening when propagating HTTP headers from Workerman to Symfony:

### Header Names Containing Underscores

HTTP field names may legally contain underscores, but PHP's CGI-style server bag cannot preserve the distinction between a dash and an underscore. Both `X-Forwarded-For` and `X-Forwarded_For` would otherwise become `HTTP_X_FORWARDED_FOR`. If a trusted proxy supplies the dash-spelled header, an attacker could append the underscore-spelled variant and control which value Symfony receives. The same collision could bypass a proxy rule that strips an application header such as `X-Internal-Admin`.

The bundle therefore discards every incoming header whose name contains `_` before constructing the Symfony server bag. A warning containing the dropped header name is written once per worker, so legitimate clients depending on underscore-containing names can be diagnosed without allowing an attacker to flood the logs on every request. This is the default and is intentionally not configurable: Workerman is the front server and must enforce the same boundary operators already expect from nginx (`underscores_in_headers off`) and Apache.

This filtering does not affect ordinary dash-spelled headers or the CGI convention for `Content-Type`, `Content-Length`, and `Content-MD5`: for example, `Content-Type` still becomes `CONTENT_TYPE`, not `HTTP_CONTENT_TYPE`.

### Cookie Header (RFC 6265)

When multiple `Cookie` header lines are present in the request, values are joined with `; ` as required by RFC 6265, rather than the standard HTTP `, ` separator. This prevents cookie smuggling where a `,` byte in a cookie value could be misinterpreted as a separator between cookies.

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

The bundle deliberately reproduces PHP's SAPI cookie-decoding semantics.
`parseCookiesFromServerBag()` splits the joined header on `;` and the first
`=` of each pair, then URL-decodes the value with `rawurldecode()` semantics
— matching the `php_raw_url_decode()` step that populates `$_COOKIE` under
PHP-FPM and every other SAPI: `%XX` sequences decode to their byte, while a
literal `+` in a cookie value is **preserved** and does not become a space
despite the common assumption that cookies use `urldecode()` semantics.
Cookie names are not decoded, exactly like PHP.

This is what makes the Symfony write path round-trip: Symfony's
`Cookie::__toString()` serialises values with `rawurlencode()`, and without
this decode a cookie holding base64 (`=`, `+`, `/`), a signature separator
(`:`), or any non-ASCII byte came back to the application in its encoded form
— silently different from what PHP-FPM would deliver for the same header.

Decoding must always run **after** splitting: an encoded `%3B` in a value is
data, never a cookie separator, so the duplicate-`Cookie`-header smuggling fix
above stays intact. Do not "optimise" this decode away or move it before the
split.

Known intentional deviations from `$_COOKIE`, kept for backwards
compatibility: duplicate cookie names keep the last value (PHP keeps the
first), and PHP's cookie-name rewriting (` ` and `.` → `_`, `name[key]` array
syntax) is not reproduced — the bundle treats names verbatim. One further
whitespace micro-deviation: PHP strips leading whitespace of a value
(`a= b` → `b`) but keeps trailing whitespace, while the bundle trims both
ends on the raw pair. Finally, PHP's SAPI stops registering cookies once
`max_input_vars` (default 1000) is reached and drops the remaining pairs
(logging an E_WARNING), while the bundle parses every pair in the header —
so a request carrying 1001+ cookie pairs sees all of its cookies here but
only the first 1000 under PHP-FPM.

### Duplicate Sensitive Headers

Duplicate `Host`, `Content-Length`, and `Authorization` headers are suspicious and may indicate request smuggling or header injection attacks. Only the first value of each is propagated to Symfony; subsequent values are silently discarded.

- **Host**: Prevents Host-header poisoning attacks
- **Content-Length**: Prevents request smuggling via conflicting Content-Length values
- **Authorization**: Prevents authorization header injection

### Control Character Rejection

Header values containing bytes `\x00-\x08`, `\x0A-\x1F`, or `\x7F` are rejected with a `MalformedRequestException` (TAB, `\x09`, remains accepted because it is legal in field values). The request handler returns `400 Bad Request` for this client input. This protects against log forging and other protocol-level attacks through malformed header values.

This check is not the response-splitting defence by itself. Response headers are independently protected by the `strpbrk()` CR/LF checks in Workerman's response writer (which covers the default `WorkermanResponse` path) and in the bundle's `StreamedResponseStrategy` header builder, which omit unsafe response headers rather than emitting them.

### Request URI and Method Validation

The `RequestConverter` also validates:

- **URI**: Control characters in the request URI are rejected (defense against log forging and URI-based access bypass)
- **Method**: Only uppercase ASCII letters are allowed (stricter than RFC 7230 to minimise routing bypass attacks), with a maximum length of 32 characters

## Middleware Header Re-Injection (Trusted-Proxy Bypass)

The bundle exposes `Request::setHeader()` (and its deprecated alias `withHeader()`) so middleware can mutate request headers in place — for example, to attach authentication tokens, override routing hints, or normalise client-supplied values. These methods are intentionally public to every middleware in the pipeline.

### The risk

Trust-sensitive headers — `X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host`, `X-Forwarded-Port`, `X-Forwarded-Ssl`, and the standardised `Forwarded` header — communicate **client-supplied network information** that downstream code uses to reconstruct the original request origin. Symfony's `Request::setTrustedProxies()` / `setTrustedHosts()` filtering exists precisely to prevent untrusted clients from spoofing these values.

Because `setHeader()` mutates the request **after** the bundle's own header sanitization has run, any middleware that re-injects these headers from untrusted input re-creates the trusted-proxy bypass class of bugs the bundle works to avoid. The trust boundary is the middleware contract: callers must understand that these methods bypass any earlier sanitization. Header mutations are restored after each request dispatch, preventing Workerman's request cache from replaying them to a later request with the same raw buffer.

### Recommended pattern

- **Run trusted-proxy filtering last.** If your application relies on Symfony's `setTrustedProxies()` / `setTrustedHosts()`, ensure that filtering runs **after** any middleware that calls `setHeader()` / `withHeader()`. The bundle does not enforce an ordering — middleware authors are responsible.
- **Scope-limit forwarding-header writes.** If a middleware legitimately needs to set `X-Forwarded-*` (e.g. a load-balancer-aware middleware that knows the proxy topology), restrict that capability to a small, audited set of services rather than exposing it to arbitrary middleware.
- **Treat middleware-supplied values as untrusted.** Even when a middleware is well-behaved, downstream code should treat any header value as attacker-controllable unless the middleware contract explicitly guarantees otherwise.
- **Prefer Symfony's `Request::setTrustedProxies()`** over re-injecting `X-Forwarded-*` from middleware. Symfony's mechanism is the canonical way to declare which upstream IPs are trusted proxies and which forwarded headers to honour.

### When this matters

- **Reverse-proxy deployments** where the application sits behind nginx, HAProxy, or a cloud load balancer and uses `X-Forwarded-*` to reconstruct the client IP / scheme / host. See [Reverse proxy](reverse-proxy.md#trusted-proxies) for the settings.
- **Multi-tenant middleware pipelines** where third-party middleware is loaded dynamically and may not be fully audited.
- **Authentication and rate-limiting middleware** that branches on `X-Forwarded-For` to identify clients — a spoofed value here can bypass IP-based rate limits or impersonate other tenants.

## Trusted Host Enforcement

Host-header poisoning is a class of attack where an attacker controls the `Host` header sent to the server, potentially affecting password-reset links, cache keys, and routing decisions made by the application.

By default, all `Host` header values from incoming requests are accepted. To restrict which hostnames your application responds to, configure `trusted_hosts` in your Workerman configuration:

```yaml
workerman:
    trusted_hosts:
        - '^example\.com$'
        - '^api\.example\.com$'
```

Each entry is a regular expression pattern (without delimiters). Symfony adds the delimiters automatically. A request whose `Host` header does not match any pattern will be rejected with a `SuspiciousOperationException`, resulting in a 400 response.

### Interaction with Symfony's `framework.trusted_hosts`

If you also configure `framework.trusted_hosts` in Symfony, note that:

- `workerman.trusted_hosts` is enforced **inside the Workerman worker process**, before the Symfony kernel handles the request.
- If both are configured, the Workerman-level enforcement is sufficient — the Symfony-level setting is redundant but harmless.
- If you use PHP-FPM alongside Workerman workers, configure both independently.

### When this matters

Configure `trusted_hosts` when your application generates absolute URLs based on the incoming `Host` header (e.g., password-reset emails, webhook callbacks, OAuth redirects). Without it, an attacker can craft a request with a spoofed `Host` header and trick the application into generating URLs pointing to an attacker-controlled domain.

## Static Files Protection

`StaticFilesMiddleware` serves files from a configured root directory. Register it as a service and add it to the server's `middlewares` list. This middleware applies security hardening to prevent accidental exposure of sensitive files:

The middleware serves files only for `GET` and `HEAD` requests, and the rules below apply to these two methods. For any other method (`POST`, `PUT`, `DELETE`, ...) the middleware does not read the file and passes the request to the application. So `POST /.env` gets the answer of your application (usually 404 from the router), never the file.

### Built-in Denylist

The following are **always blocked** (requests return 404):

- **Dotfiles and dot-directories**: Any path component starting with `.` is rejected (e.g., `.env`, `.git/HEAD`, `.htaccess`, `.hidden/secret.txt`).
- **Editor backup residue**: any name ending in `~` (vim/emacs backups, e.g. `index.php~`) and any name wrapped in `#...#` (emacs autosaves) is rejected. The `#...#` rule is enforced defensively at the path-component level — normal HTTP path parsing already strips `#` fragments, so fragment-style names are in practice unreachable through URLs.
- **Source and executable extensions**: `.php`, `.phar`, `.phtml`, `.phps` and `.inc` files are never served. The check applies to every dot-separated segment of the suffix, so a blocked extension is caught wherever it appears in a compound name (`x.php.bak`, `x.php.txt`, `x.phar.gz`).
- **Credentials, dumps and logs**: `.sql`, `.log`, `.pem`, `.key`, `.crt`, `.sqlite`, `.sqlite3`, `.db` — also checked in every segment of a compound suffix.
- **Editor backup and deploy-residue extensions**: `.bak`, `.orig`, `.rej`, `.save`, `.swp`, `.swo`, `.tmp`, `.old`, `.dist` — blocked as the final extension of a file only. An interior segment (`app.dist.js`) or a directory name (`assets.dist/`) is not a leak signal on its own; the contents are still covered by the rules above (and by the allowlist when configured).
- **Well-known leak files**: `composer.json`, `composer.lock`, and `package.json` are blocked.
- **Server configuration files**: `.htaccess` and `.htpasswd` are blocked.

### Extension Allowlist

To restrict which file types are served, configure an explicit extension allowlist:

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

When `$allowedExtensions` is set, only files with one of the listed extensions are served — all others return 404 for `GET` and `HEAD`. Files without an extension, including names ending in a dot, are not served. The denylist (dotfiles, `.php`, etc.) takes precedence and is always enforced regardless of the allowlist setting.

> **Note:** The `servers[].static_files.allowed_extensions` YAML key exists only for the deprecated `serve_files`/`root_dir` path and has **no effect** on a `StaticFilesMiddleware` registered as a service, which is the setup shown above — a service-registered middleware reads its allowlist exclusively from the `$allowedExtensions` constructor argument. Setting the YAML key while using a service-registered middleware does nothing except surface the deprecation notice for the `static_files` node (announced in `config:dump-reference` and emitted when the config is processed).

### Symlink Protection

By default, `StaticFilesMiddleware` refuses to serve files that are accessed through a symlink under the static root directory (`$followSymlinks: false`). This prevents an attacker or a compromised tool from creating a symlink inside the public directory to expose files outside the intended root.

To restore the previous behaviour and allow symlinks to be followed, set `$followSymlinks: true`:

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

When `$followSymlinks` is `false` (default), any path component inside the root directory that is a symlink will cause the request to be treated as a non-existent file, passing control to the next middleware.

The middleware keeps the resolved path of a file in a cache for 60 seconds. Before each answer from the cache, it checks that no component of this path under the root is a symlink. This applies to both values of `$followSymlinks`. When a component became a symlink, the middleware resolves the request again.

Workerman opens the file by name after this check. A change between these two steps is not detected. Do not let users or programs that you do not trust create symlinks in the root.

### Security Considerations

- **Keep `$rootDirectory` isolated**: Point `$rootDirectory` to a dedicated public directory (e.g., `%kernel.project_dir%/public`). Never set it to the project root or a directory containing `.env`, source code, or VCS metadata.
- **Prefer the allowlist over the denylist**: without `$allowedExtensions`, the default posture is "serve everything except the denylist above" — safe for a directory that contains only public assets, but the denylist is a last line of defence, not a guarantee. Configure `$allowedExtensions` to only permit the file types your application actually serves as static assets.
- **Disable symlinks**: Keep `$followSymlinks: false` (default) to prevent symlink-based file disclosure unless your application explicitly requires symlinks inside the public directory.
- **404 for blocked files**: For `GET` and `HEAD`, denied files always return a 404 response (identical to non-existent files). This prevents attackers from probing whether a blocked file exists.
- **Pre-compressed variants**: with `$precompressed` enabled, a variant is served only when the plain file exists and passes all checks. The denylist applies to both files, and also to the target of a variant that is a symlink. The allowlist applies to the plain file. A direct request for `app.js.br` still needs `br` in the allowlist. Each encoding gets its own `ETag`, so a poisoned or stale cache entry for one encoding cannot be served for another.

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
It works when one response has a secret (for example a CSRF token) and also text that the attacker controls (for example a search term from the URL).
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
A very wide range (for example `0.0.0.0/0`, `::/0` or `::ffff:0.0.0.0/96`) is allowed and only logs a warning at `start` and `restart`: each client in it can then choose its address.
A connection that waits for its header uses a `max_connections` slot, and `connection_timeout` ends it.
With `connection_timeout: 0` it can stay open without limit, so do not combine `proxy_protocol` with it.
Do not set `trusted_proxies: REMOTE_ADDR` on such a server: `REMOTE_ADDR` is the address of the client, so this trusts the `X-Forwarded-*` headers of each client.

## Connection Timeouts (Slowloris Protection)

The HTTP server exposes configurable timeouts to protect against slowloris-style denial-of-service attacks, where a small number of clients exhaust worker concurrency by sending data very slowly or keeping connections idle indefinitely.

### connection_timeout

The maximum time (in seconds) to wait for a complete request (headers + body) on a newly established connection. The same limit applies to the second and later requests on a keep-alive connection: the time counts from the moment the sweeper sees the first bytes of the new request. If the client does not send the complete request within this window, the connection is closed. This prevents slow-read attacks where an attacker sends headers or body data byte-by-byte.

Default: `120` seconds. Timeout checks run from a shared worker-level sweeper, so a connection may remain open until the next sweep (at most approximately one quarter of the smallest configured timeout, with a minimum one-second interval). Because activity is tracked at whole-second granularity, a connection may also be closed up to about one second *before* its exact timeout. Set to `0` to disable the timeout entirely: the sweeper is not armed and incomplete requests are never closed by the bundle (not recommended — removes slowloris protection).

### keepalive_timeout

The maximum idle time (in seconds) to keep a keep-alive connection open after the previous request has been fully processed. If no new request arrives within this window, the connection is closed. This prevents idle connections from consuming worker capacity indefinitely.

While a response is still being sent (for example a big file to a slow client), the timeout counts the time in which the server could send no bytes, not the total time. The server can send more bytes only when the operating system has free space in the socket buffer. A client that reads slowly can thus leave a long gap between two writes, although it reads without a pause.

A connection that the server closed can still have data to send. If the server can send no bytes for one more timeout window, it destroys the connection. This frees the socket, the send buffer and the open file. If the applicable timeout is `0`, the other timeout sets the window. A very slow client can lose the end of a large response. A higher `keepalive_timeout` prevents this.

Default: `30` seconds. As with `connection_timeout`, enforcement uses the shared sweeper's interval rather than a dedicated timer for each connection. Set to `0` to disable the timeout: idle keep-alive connections are then never closed by the bundle.

### body_size_cap (per-server)

In addition to the global `max_package_size`, each server can be configured with a per-server `body_size_cap` that overrides the global limit for that specific server. This allows tightening limits on public-facing endpoints while keeping larger limits for internal endpoints.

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

- **connection_timeout protects against slowloris**: Without this timeout, an attacker can open many connections and send data extremely slowly, holding each worker process indefinitely. Setting this to a reasonable value (e.g., 30-120 seconds) limits the window of exposure.
- **keepalive_timeout limits idle connections**: Long-lived idle keep-alive connections reduce the number of available worker slots. A short keepalive timeout (e.g., 15-30 seconds) frees capacity quickly.
- **The timeouts do not limit a slow reader of a big response**: while bytes keep moving, the connection stays open and the server keeps the file handle and the send buffer. Use a reverse proxy to set a minimum download speed if you need one.
- **body_size_cap for defense-in-depth**: Even with a global `max_package_size`, setting tighter per-server limits on endpoints that expect small payloads (e.g., API endpoints) provides an additional layer of protection against oversized payloads.
- **Timeouts share one worker-level sweeper**: enforcement runs from a single persistent timer per worker, not per-connection timers, so individual connection events never add or remove timers. A slowloris attack on one connection affects other connections only through the shared sweep interval derived from the smallest configured timeout.

## SSL Certificate and Key Validation

When configuring HTTPS servers, the `local_cert` and `local_pk` options specify the paths to the SSL certificate and private key files:

```yaml
# config/packages/workerman.yaml
workerman:
    servers:
        - name: 'TLS webserver'
          listen: 'https://0.0.0.0:443'
          local_cert: '%kernel.project_dir%/config/tls/server.crt'
          local_pk: '%kernel.project_dir%/config/tls/server.key'
```

WebSocket listeners (`ws://`, `wss://`) are not supported yet, so there is no WebSocket-over-SSL configuration. The [design note](websocket.md) records the decision. Both files must be PEM-encoded, existing, and readable by the server process.

> **Note:** **Symlinked certificate and key paths are rejected.** If your deployment points `local_cert` or `local_pk` at a symlink, the server fails to start with `SSL certificate path must not be a symlink: <path>` or `SSL private key path must not be a symlink: <path>` — deploy the actual files instead.

These paths are validated before being passed to the TLS stream context:

### Regular File Check

Both paths must point to **regular files**. Configuration pointing to:
- **Directories** are rejected with a clear error message.
- **FIFO/named pipes** are rejected.
- **Device files** (e.g., `/dev/zero`, `/dev/random`) are rejected.

This prevents an attacker or misconfiguration from causing the TLS stack to read unbounded bytes from a device file or hang on a FIFO.

### Symlink Protection

Symlinked certificate and key paths are **rejected by default**. This prevents:
- **Symlink-based file disclosure**: An attacker who controls a compromised tool or deployment process cannot create a symlink pointing the cert/key to a different file.
- **Unintended key material exposure**: A symlink swapped at runtime would load different credentials than expected.

### Error Messages

- `SSL certificate path must not be a symlink: <path>`
- `SSL private key path must not be a symlink: <path>`
- `SSL certificate path must be a regular file: <path>`
- `SSL private key path must be a regular file: <path>`

These checks are applied in addition to the existing `is_readable()` validation, which catches non-existent files and permission issues.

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
The check of `ciphers` opens one local socket on `127.0.0.1`. If the system refuses this socket, the server starts without the check and writes a `[WARN]` line to the PHP error log. A wrong list then refuses every TLS 1.2 client.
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

`build.exclude_patterns` are user-supplied PCRE regexes applied to every file path during
`workerman:build:phar`. A pathological pattern such as `(a+)+` could otherwise backtrack
catastrophically and hang the build. Two layers prevent that:

- **Rejected at compile time**: patterns with nested unbounded quantifiers, and patterns PCRE
  refuses to compile, fail with `InvalidArgumentException` before the source tree is traversed.
- **Bounded at match time**: for the whole filtering pass the PCRE backtrack and recursion limits
  are lowered to fixed ceilings and restored afterwards. A pattern that hits a limit stops the
  build with an error that names the pattern and the path.

The threat is an accidental denial of service by the person configuring the build, not a remote
attacker: patterns come from your own configuration. Details and safe idioms:
[build-packaging.md](build-packaging.md).

## SFX Download Protection (Zip-Slip)

The `SfxDownloader` downloads and extracts `phpmicro.sfx` from upstream HTTPS mirrors. Before extracting a downloaded ZIP archive, each entry name is validated against path traversal attacks (zip-slip):

- **Backslashes**: Entry names containing backslashes (`\`) are rejected.
- **Absolute paths**: Entry names starting with `/` or a Windows drive letter (`C:\`) are rejected.
- **Path traversal**: Entry names containing `..` segments after normalization are rejected.
- **Destination containment**: Entries are extracted one at a time, and every extracted entry's resolved target must stay inside the destination directory. The deepest already-existing ancestor of each target is resolved with `realpath()` and checked against the resolved destination, so an entry such as `sub/evil.bin` cannot escape through a pre-existing symlink (`sub` → outside directory) planted inside the destination tree — an escape the name-level rules alone cannot see. Every entry that is extracted passes both the name rules and the containment check.

Note that `ZipArchive::extractTo()` materialises symlink entries as regular files rather than creating links, so an archive cannot plant a symlink at extraction time; the containment check guards the destination's pre-existing state instead.

If any entry fails validation, the build aborts with a `\RuntimeException`.

## SFX Download Protection (Redirect Scheme)

SFX downloads are always redirected manually: automatic redirect following is disabled in the
stream context (`follow_location: 0`) in **every** mode, so PHP's `http` wrapper never follows a
redirect on the bundle's behalf. Each hop is inspected before it is followed:

- **Cross-scheme downgrades (HTTPS → HTTP) are blocked** with a hard error
- **Redirects to any non-HTTP(S) scheme** (`file://`, `php://`, `ftp://`, ...) are blocked
  with a hard error, regardless of the origin scheme
- Redirects within HTTP(S) (including HTTP → HTTPS upgrades) are still followed, up to the
  5-hop limit; exceeding the limit errors
- A redirect target that cannot be resolved against the base URL is rejected with an error

This policy is active in both `--insecure` and default mode: `--insecure` (or
`build.sfx.allow_insecure: true`) disables TLS peer verification only (`verify_peer` /
`verify_peer_name`) and does not relax the redirect policy. Whether a checksum is configured
has no effect on it either.

Additionally, downloads are capped at a maximum size (256 MiB by default): a response
exceeding the limit aborts the download and removes the partial file, so a hostile or
misconfigured mirror cannot fill the filesystem.

## Status File TOCTOU Protection

`ServerManager` reads and removes status and connections files written by the Workerman master process (`SIGIOT` for status, `SIGIO` for connections). The read-then-unlink sequence is a classic TOCTOU (time-of-check, time-of-use) vulnerability: a local attacker (or another process) on the same host can swap the file between the read and the unlink, redirecting the unlink at an arbitrary path.

### Defence

The `consumeFile()` method uses an **atomic rename-before-read** pattern:

1. The file at `$path` is atomically renamed to a unique temporary path within the same directory (`rename()` is atomic on the same filesystem).
2. After the rename, `$path` no longer exists — a symlink swap at the original path cannot redirect the subsequent read or unlink.
3. The content is read from the renamed temp path.
4. The renamed temp path is unlinked. Since this path was created by our own `rename()`, it is not subject to symlink swaps.
5. Unlink failures are surfaced to the PSR-3 logger instead of being silently suppressed with `@`.

### When this matters

- **Multi-user hosts**: An attacker with write access to the runtime directory (or a compromised sibling process) cannot redirect the `unlink()` to a different file.
- **Shared runtime directories**: If the runtime directory is shared between multiple services or users, the TOCTOU window is broader.

### Verification

- The `testConsumeFileRemovesOriginalInodeAfterRename` test verifies that after `consumeFile()`, a new file at the original path has a different inode.
- The `testConsumeFileCreatesNoOrphanedTempFiles` test verifies cleanup.
- The `testConsumeFileReturnsContentAndRemovesTempFile` test verifies normal operation.

## Runtime Directory Permissions

Runtime directories (PID file, log files, stdout files) are created with mode `0700` (owner-only access). This prevents other users on multi-user systems from reading process-control artifacts such as PID files and status files.

### When this matters

- **Multi-user hosts**: Shared CI runners, containers with multiple service accounts, or any environment where the process user should not be able to read another user's runtime files.
- **PID file protection**: An attacker who can read the PID file can signal the workerman master process.
- **Status file protection**: Status files contain internal process state that should not be visible to other users.

### Behaviour

- Runtime directories are created automatically with `0700` permissions when they do not exist.
- If the directory already exists, its permissions are not modified — ensure it was created with appropriate restrictive permissions if it was pre-created.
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
When `root` starts the server with a `user`, the group of that user can write the status and stdout files, because the workers add to them.

Keep these limits in mind:

- The account must be able to reach the directory. Each parent directory needs the `x` permission for it.
- In a sticky directory (mode `1777`), an account cannot replace a file of another user. Do not put the files of the server there.
- The server treats the group `root` like the user `root`. Do not put the `user` from the config into the group `root`.
- When the workers run as `root` (no `user`), do not give another user the `var/` directory or one of its parents. Set `user` and `group`.
- This protection covers only the files of the server. It does not cover the code that `root` loads. In a root start, the PHP files in `var/cache` run as `root`. If the `user` can write to `var/cache`, that user can run code as `root`.

`restart -d --zero-downtime` sends signals to processes that it learns from the files next to `pid_file`.
So when `root` runs the server and another user can change that directory, the command refuses, and the server does not use `<pid_file>.handover` or its lock file.
Start the server as that user instead.
For a server without scheduled tasks, you can also put `pid_file` into a directory that only `root` can change.

For a root start, keep `var/cache` owned by `root`, and warm up the cache as `root`.
Give the `user` only the directories that the application writes, for example `var/log` and `var/run`.
If the application writes its own cache files, give them a directory outside the compiled container.
Where you can, do not start as `root`: use a port of 1024 or higher behind a reverse proxy.

## Config Cache File Protection

The `ConfigLoader` reads the application configuration from a cached PHP file generated during cache warm-up (`{cacheDir}/workerman/config.cache.php`). This file is loaded via `require` at boot time.

### Trust Requirement

The configuration cache file is a PHP file that gets executed. Any attacker who can write to the cache directory can achieve arbitrary code execution by modifying this file. The bundle relies on the standard Symfony assumption that the **cache directory is not writable by untrusted users**.

### Permission Validation

To mitigate misconfiguration, the bundle validates the cache file **and its
containing directory** before loading it:

- **Directory write check**: If the cache directory is world-writable
  (permissions include `o+w`), loading is **refused**. Replacing the cache
  file requires write permission on the directory, not on the file itself,
  so the directory is the primary object checked.
- **Directory group check**: If the cache directory is group-writable
  (`g+w`) by a group the current process does not belong to — neither its
  effective group nor any supplementary group — loading is **refused**. A
  group-writable directory whose group is a group the process belongs to
  (e.g. `0770` combined with `chgrp` to the webserver group) is
  accepted.
- **Ownership check**: If the cache file is not owned by the process's
  effective user ID, loading is **refused** — a file another user could
  replace would be owned by that user.
- **World-writable file check**: As a secondary signal, a cache file that is
  itself world-writable is **refused**.
- **Unreadable metadata**: If the file or directory metadata cannot be
  read, a **warning naming the path is emitted** — logged via the PSR-3
  logger when one is configured, written to the log via `error_log()`
  otherwise — and loading proceeds; the check degrades loudly instead of
  silently disappearing. `error_log()` (not `trigger_error`) is used for the
  no-logger path so a throwing error handler (e.g. Symfony's
  `DebugErrorHandler` in debug mode) cannot turn the advisory fail-open
  warning into a hard boot failure. This fail-open branch is a defensive
  guard: `loadFromCache()`
  gates on `is_file($cachePath)` first, and on POSIX statting `dir/file`
  requires search (`x`) permission on the containing directory and every
  ancestor — strictly more than statting `dir` itself — so whenever
  `is_file()` returns `true`, the four metadata reads (`fileperms`/
  `filegroup` on the directory, `fileperms`/`fileowner` on the file) all
  succeed too. The warn branch is therefore reachable through the public API
  only in a TOCTOU window (the file is unlinked between the gate and the
  reads) or on filesystems where the POSIX implication does not hold (ACLs,
  extended attributes). When `is_file()` itself returns `false` — e.g. the
  containing directory is not searchable (no `x` permission), so `stat()` on
  paths inside it fails with `EACCES` — loading falls back to `loadFresh()`:
  when no config was set via setters (the normal server boot path) the caller
  gets a `LogicException` ("Configuration not available"), not the warning;
  in a process that did set config via setters (e.g. cache warmup) the
  in-memory config wins and no exception occurs.
- **Scope**: The checks cover POSIX owner and permission bits only. They do
  not cover ACLs, extended attributes, or filesystems that do not support
  POSIX permissions.
- **Ownership requirement**: the cache file must be written and loaded by
  the same user. Warm up the cache with the runtime user, or `chown` the
  cache file to that user after warm-up. A mismatch is refused in the
  launcher process (`Runner::run()`, before any worker forks) with a
  `RuntimeException` naming both UIDs — unless the documented opt-out is
  set, in which case it degrades to a warning (see [Guard
  downgrade](#guard-downgrade-explicit-opt-out)).

### When this matters

- **Multi-tenant environments**: Shared hosting or CI runners where the cache directory might be accessible to other users.
- **Container image builds**: warming the cache as `root` during a Docker
  build and starting the server as a non-root user (`USER www-data`) trips
  the ownership check. This is the single most common containerised layout
  and is now a hard boot failure, not a warning — see [Containerised
  deployments (Docker)](#containerised-deployments-docker) below. Deployments
  that cannot re-own or re-warm may opt out explicitly — see [Guard
  downgrade](#guard-downgrade-explicit-opt-out) below.
- **Containerised deployments**: Containers with overly permissive `umask` settings (e.g., `umask 0000`) can produce world-writable cache files and directories.
- **Development setups**: Developers running with `umask 0000` or cache directories created with `0777` permissions.

### Remediation

Ensure the cache directory has restrictive permissions:

```bash
chmod 0700 var/cache/<env>/workerman/
```

Or, if the web server and CLI users differ, use a shared group:

```bash
chmod 0750 var/cache/<env>/workerman/
chgrp <webserver-group> var/cache/<env>/workerman/
```

(`<env>` is the Symfony environment segment, e.g. `prod`.) The guard checks the directory
*containing* the cache file — `var/cache/<env>/workerman/` — so permissions must be set
on that directory, not on `var/cache/` itself, and for every environment you deploy.

Because the cache file must also be **owned by the runtime user** (see the
Ownership check above), a cache warmed up by a different user — e.g. a
deploy script running as `root` or a CI user, with the server later
running as `www-data` — is refused at boot. Either warm up with the
runtime user:

```bash
sudo -u <runtime-user> bin/console cache:warmup
```

or re-own the cache directory after warm-up (the `workerman` directory has mode 0700, so the file alone is not enough):

```bash
chown -R <runtime-user> var/cache/<env>
```

If neither is possible in your deployment (managed build systems, sudoless
image builders, frozen base images — cases that cannot change who warms the
cache), the bundle offers an explicit, documented downgrade: see [Guard
downgrade](#guard-downgrade-explicit-opt-out) below.

### Containerised deployments (Docker)

The step-by-step guide for the runtime user is in [Deployment](deployment.md#config-cache-and-the-runtime-user).

The most common way to trip the ownership check is the standard Docker
layout where the cache is warmed at image build time and the server runs
as a different user:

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

The `cache:warmup` step runs as `root`, so `var/cache/<env>/workerman/config.cache.php`
is owned by UID 0. When the container later starts the server as `www-data`,
`ConfigLoader` refuses to load the cache file, and the launcher process
aborts with a `RuntimeException` before any worker forks — the whole start
sequence dies.

The fix is to warm up as the runtime user, or to change the owner of the whole `var` directory after the warm-up.
A tested Dockerfile is in [Deployment](deployment.md#docker).

The same applies to any deploy-user/runtime-user split: deploy scripts, CI
runs and `sudo` invocations must either run the warm-up as the runtime user
or re-own the cache afterwards.

### Guard downgrade (explicit opt-out)

Environments that **cannot** remediate — managed build systems that warm the
cache as another user and offer no re-own hook, sudoless image builders,
frozen base images whose warm-up step ran before a later ownership change —
can explicitly opt out of the refusals. This is a **documented security
downgrade**, acceptable only when the cache directory is trusted as-is:

```bash
WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE=1 bin/console workerman:server start
```

The variable is read from the environment (`$_SERVER`/`$_ENV`/`getenv()`) of
the booting process, so it works in every mode that loads the cache — the
console, the launcher, the runtime, and PHAR/BIN builds. Only an unambiguous
truthy value (`1`, `true`, `on`, `yes`, case- and whitespace-insensitive)
enables the downgrade; the variable absent, empty, or set to anything else
(`0`, `false`, `no`, `off`, or a typo such as `ture`) means strict behaviour.
The opt-out fails closed: a mistyped value never unlocks the guard.

**With the opt-out set**, the four refusal checks — directory world-writable,
directory group-writable by a foreign group, cache file owned by another
uid, cache file world-writable — no longer refuse loading. Each refusal
branch degrades to the advisory warning path used for unreadable metadata:
the message (naming the uid or permission problem) is emitted via the PSR-3
logger when one is configured and written to the log via `error_log()`
otherwise, and loading proceeds. The guard stays on in a degraded sense:
every signal that would have refused boot is still surfaced at boot, so a
previously strict deployment that sets the opt-out sees warnings, not
silence.

**Without the opt-out**, behaviour is unchanged: all four checks refuse
loading exactly as described above, with the same error messages. Strict
mode is the default — there is no behaviour change for existing users.

**Why the downgrade matters**: the cache file is a PHP file that gets
executed via `require` at boot. Anyone who can write the cache directory
can replace it and achieve arbitrary code execution in the context of the
runtime user. The opt-out is sound only when the directory really is
trusted — a container built by a pipeline you control, mounted read-only,
with no other user able to write it. It does **not** make a public-writable
directory safe; it makes the bundle stop refusing to boot on one.

Per the decisions policy (`docs/helpers/decisions.md`, DEC-006: "Do not
loosen these without an explicit, documented reason"), the downgrade is
deliberate, named, and visible in the boot log whenever it degrades a
check.

## SFX Checksum Requirement

The build **fails** if no SHA-256 checksum is configured, unless `--unsafe-no-checksum` is explicitly
passed. This ensures supply-chain integrity by default:

- `--sfx-checksum=HASH` or config `build.sfx.sha256` → the downloaded artifact is verified
  against the checksum immediately after download, **before** it is extracted
- `--unsafe-no-checksum` → no verification (not recommended)
- Neither → build aborts with an error

## Master Process Fingerprint (PID File Hardening)

`ServerManager` identifies the Workerman master process before sending signals (SIGINT, SIGQUIT, SIGUSR1, SIGUSR2, SIGIOT, SIGIO). Without hardening, the identification relied on a loose `str_contains($cmdline, 'WorkerMan')` check against `/proc/$pid/cmdline` — a substring match that could misidentify any co-located process whose command line happens to contain the word "WorkerMan" (an unrelated binary, a script with that name in its path, a build tool). A misidentification could lead to `SIGKILL` being sent to an unrelated process, causing a denial-of-service on adjacent services.

A later revision added `|| str_contains($cmdline, 'php')` to that fallback, which made the check **vacuous**: every PHP process on the host matched — `php-fpm` children, a `composer` run, a cron script, an unrelated Symfony command, even the process asking the question. This was removed again (issue #584); see [Fallback Behaviour](#fallback-behaviour) for what the check enforces today.

### Defence

`ServerManager` writes a **fingerprint file** alongside the PID file (`<pid_file>.fingerprint`). The fingerprint records:

- **PID**: the process ID of the master
- **Start time**: clock ticks since boot, read from `/proc/$pid/stat` field 22. **Linux only** — on POSIX without `/proc` the value is recorded as `0` and the start-time check is disabled.
- **UID**: the Unix user ID of the master process

Before sending any signal, `ProcessInspector` reads the fingerprint and verifies that the candidate PID matches **all three** fields:

1. **PID match**: the candidate PID equals the recorded PID
2. **UID match**: the candidate process is owned by the same Unix user
3. **Start time match**: the candidate process has the same start time as the recorded fingerprint (Linux only)

The start time check is the strongest defense against PID reuse: even if the original master process died and its PID was reassigned to an unrelated process, the new process will have a different start time and will be rejected.

**Non-daemon mode**: the fingerprint is written by `ServerManager` before the runner starts (the CLI process becomes the master).

**Daemon mode**: `Worker::daemonize()` forks twice and the launcher process exits, so the launcher PID is not the master PID. The bundle runs Workerman through `MasterWorker` (a `Workerman\Worker` subclass), which records the fingerprint from **inside the real master process** immediately after the PID file is written (`saveMasterPid()`). The fingerprint therefore describes the actual master PID in every mode — the daemon-mode gap documented in earlier revisions of this file is closed (issue #584). Until the master has started, `ProcessInspector` fails closed rather than signalling an unverifiable PID.

### Fallback Behaviour

If the fingerprint file does not exist (e.g. after upgrading from a version that did not write fingerprints, or if the write failed), `ProcessInspector` falls back to a strict command-line check against the process title Workerman assigns to its master process — `WorkerMan: master process ...`. The check requires that exact title; a process whose cmdline merely contains the word "php" (or "WorkerMan" elsewhere) is **rejected**.

**Runtime dependence**: `cli_set_process_title()` rewrites the argv memory area, and the effect is visible in `/proc/$pid/cmdline` on most PHP builds — but on PHP >= 8.5 some builds keep the original argv. On those runtimes the strict fallback may also reject the *real* master when no fingerprint exists; the command then fails closed ("not running"). The fingerprint is written automatically on every start (including daemon mode), so a single restart after upgrading restores full control-plane operation. This is the documented trade-off: refusing to signal an unverifiable PID is preferred over signalling an unrelated process.

Verification is **fail-closed**: when the cmdline cannot be read (a process owned by another user under `hidepid`, a non-Linux host without `/proc`), `isMasterRunning()` logs a warning and returns `false` — the caller refuses to signal. Earlier revisions returned `true` in this situation (fail-open in the direction of sending a signal); that behaviour is gone (issue #584).

### Operator impact

The fail-closed behaviour is invisible in normal operation — the
fingerprint is written on every start — but three situations trip it:

- **Upgrading with a running master.** Versions before 0.25.0 never wrote
  a fingerprint sidecar. If the code is upgraded while a master started
  by an older version is still running, `stop`, `reload` and `status`
  can only use the cmdline fallback — which fails closed with PHP >= 8.5
  argv behaviour or an unreadable `/proc`, and on non-Linux hosts always
  fails closed. Stop the server **before** upgrading; if you already upgraded,
  terminate the old master by hand and start the new version once — see
  [UPGRADE.md](../UPGRADE.md#upgrading-to-025).
- **Non-Linux hosts.** The cmdline fallback is Linux-only, so without a
  fingerprint file every control command reports "Workerman is not
  running." even when the server is up. On macOS/BSD the fingerprint is
  the only verification channel (PID + UID; the start-time check is
  Linux-only): do not delete `<pid_file>.fingerprint` by hand on a
  working deployment, and run the console as the same user that started
  the server. Non-`/proc` liveness checks (e.g. `ps -o comm=`) are
  deliberately **not** implemented: they cannot match the process title
  cross-user, and a looser match would re-open the identity-verification
  hole of issue #584.
- **Daemon-start window.** `start -d` returns before the master has
  written its pid file; the fingerprint appears only when the master
  reaches `MasterWorker::saveMasterPid()` a moment later. A `stop`,
  `reload` or `status` in that window reports "Workerman is not running"
  (no pid file yet) or "Cannot verify master process \<pid\>" (pid file
  present but no fingerprint sidecar yet)
  — wait for `<pid_file>.fingerprint` to appear, then retry.

### When this matters

- **Multi-user hosts**: Shared CI runners, containers with multiple service accounts, or any environment where an attacker could spawn a process whose command line contains "WorkerMan" (or any plain PHP process — earlier revisions accepted any cmdline containing "php").
- **Shared runtime directories**: If the PID file directory is shared between multiple services or users, an attacker could write a fake PID file pointing to an unrelated process.
- **PID reuse**: After a master process dies without a clean `stop()` (OOM kill, `SIGKILL`, host reboot with a persisted pid file), its PID may be reassigned to an unrelated process. The start time check prevents the new process from being misidentified as the master; without a fingerprint, the strict cmdline check (master process title) rejects the reused PID.

### Verification

- `testDaemonModeWritesMasterFingerprint` (in `tests/WorkermanCommandTest.php`) verifies end to end that a `start -d` deployment produces a fingerprint for the real master PID (issue #584).
- `testStopWithStalePidFileDoesNotSignalForeignProcess` (in `tests/WorkermanCommandTest.php`) runs the console `stop` command with a stale pid file pointing at a plain PHP process and asserts no signal is sent (issue #584 end-to-end regression).
- `testIsRunningUsesFingerprintWhenAvailable` (in `tests/ServerManagerTest.php`) verifies that `isRunning()` returns true when the fingerprint matches the PID file PID.
- `testIsRunningRejectsUnrelatedProcessWithFingerprint` (in `tests/ServerManagerTest.php`) verifies that `isRunning()` returns false when the fingerprint PID does not match the PID file PID.
- `testIsRunningWithoutFingerprintRejectsPlainPhpProcess` and `testIsRunningWithoutFingerprintAcceptsMasterTitleProcess` (in `tests/ServerManagerTest.php`) verify the strict cmdline fallback: a plain PHP process is rejected, a process carrying the `WorkerMan: master process` title is accepted (issue #584).
- `testStopRefusesToSignalPlainPhpProcessWithoutFingerprint`, `testReloadRefusesToSignalPlainPhpProcessWithoutFingerprint`, `testGetStatusRefusesToSignalPlainPhpProcessWithoutFingerprint` and `testGetConnectionsRefusesToSignalPlainPhpProcessWithoutFingerprint` (in `tests/ServerManagerTest.php`) verify that every signal path refuses to signal when verification fails (issue #584).
- `testKillOrphanedIntermediateForkWithFingerprintDoesNotKillUnrelatedProcess` (in `tests/ProcessInspectorTest.php`) verifies that `killOrphanedIntermediateFork()` does not kill a process whose PID does not match the fingerprint.

## Composer Audit Advisory Suppression Policy

`composer.json` enables `audit.block-insecure: true`, which prevents Composer
from installing packages with known security vulnerabilities. The
`audit.ignore` list is **intentionally empty** — no Composer security
advisory is suppressed.

### Why the ignore list is empty

Suppressed advisories shadow real risk. The `audit.ignore` field is global:
an entry hides the advisory regardless of whether the affected package is
reached via `require` (production) or `require-dev` (development only). If a
transitive non-dev dependency ever pulls in the affected package, the
suppression hides the warning, shipping a known vulnerability to production
users.

### How dev-only advisories are handled

Advisories that affect only `require-dev` dependencies (e.g. PHPUnit,
development-only Symfony components) are **not suppressed**. Instead, CI and
production audits run `composer audit --no-dev`, which excludes the entire
`require-dev` dependency set. This means:

- Development-only advisories do not block CI or production installs.
- Production-only advisories are never hidden by a global suppression.
- The `audit.ignore` list stays empty, so no advisory is ever silently
  hidden from `composer audit` (full, with dev) run by contributors locally.

### Historical context

The `audit.ignore` list previously contained three advisory IDs
(`PKSA-d1rr-z8zb-qnm7`, `PKSA-py8y-z9q7-q197`, `PKSA-xf5h-y6vg-qj98`),
all affecting packages reachable only through `require-dev`
(`phpunit/phpunit` and `symfony/runtime` in development-only Symfony
versions). These were suppressed to keep CI green when upstream had not yet
released a patch. After verification that each affected package was dev-only,
the entries were removed and replaced with the `--no-dev` audit strategy.

### Policy for future suppressions

If an advisory must be suppressed temporarily:

1. **Verify scope**: Run `composer why <package>` and confirm the affected
   package is only reachable through `require-dev`. If it is reachable via
   `require`, do not suppress — update the dependency instead.
2. **Document the justification**: Add an entry in `docs/security.md` under
   this section, with the advisory ID, affected package, CVE/link, the
   `composer why` output proving dev-only scope, and the date.
3. **Remove promptly**: Remove the `audit.ignore` entry as soon as the
   upstream package releases a patched version.
4. **Prefer `--no-dev`**: If the advisory only affects dev dependencies,
   prefer the `--no-dev` audit strategy over suppressing the advisory ID.

### Verification

- `testAuditIgnoreListIsEmpty` (in `tests/ComposerConfigTest.php`) asserts
  that `audit.ignore` is an empty array, preventing accidental re-introduction
  of suppressed advisories.
- `testComposerAuditNoDevIsClean` (in `tests/ComposerConfigTest.php`) runs
  `composer audit --format=json --no-dev` and asserts that the production
  dependency set has zero advisories.
- `testComposerAuditProducesValidJson` (in `tests/ComposerAuditE2ETest.php`)
  verifies the audit command runs and produces valid JSON output.
