<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use CrazyGoat\WorkermanBundle\Messenger\ConsumerConfig;
use CrazyGoat\WorkermanBundle\Metrics\MetricsEndpoint;
use CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\FileMonitorWatcher;
use CrazyGoat\WorkermanBundle\Util\LogFilePath;
use CrazyGoat\WorkermanBundle\Worker\EventLoop;
use CrazyGoat\WorkermanBundle\Worker\SocketContext;
use CrazyGoat\WorkermanBundle\Worker\SslContext;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;

final readonly class ConfigurationTreeBuilder
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $root = $definition->rootNode();

        $root->addDefaultsIfNotSet();
        $children = $root->children();

        $this->configureTopLevelPrimitiveNodes($children);
        $this->configureWarmNode($children);
        $this->configureIntegrationsNode($children);
        $this->configureRestartNode($children);
        $this->configureMetricsNode($children);
        $this->configureSchedulerNode($children);
        $this->configureProcessesNode($children);
        $this->configureServersNode($children);
        $this->configureMessengerNode($children);
        $this->configureReloadStrategyNode($children);
        $this->configureXSendfileNode($children);
        $this->configureBuildNode($children);

        $children->end();
        $root->end();
    }

    private function configureTopLevelPrimitiveNodes(NodeBuilder $node): void
    {
        $node
            ->scalarNode('runtime_dir')
                ->info('Deprecated, has no effect. To move the runtime files, set the WORKERMAN_RUNTIME_DIR env var.')
                ->setDeprecated('crazy-goat/workerman-bundle', '0.38.0', 'The "%path%" option has no effect and will be removed in 1.0. Remove it. To move the runtime files, set the WORKERMAN_RUNTIME_DIR env var.')
                ->defaultValue('%kernel.project_dir%')
                ->end()
            ->scalarNode('user')
                ->info('Unix user of processes. Default: current user')
                ->defaultNull()
                ->end()
            ->scalarNode('group')
                ->info('Unix group of processes. Default: current group')
                ->defaultNull()
                ->end()
            ->integerNode('stop_timeout')
                ->info('Max seconds of child process work before force kill')
                ->defaultValue(2)
                ->end()
            ->booleanNode('graceful_sigterm')
                ->info('Treat SIGTERM like SIGQUIT: a running request may finish before the worker stops. Docker and Kubernetes send SIGTERM; keep the default false to preserve the fast stop.')
                ->defaultFalse()
                ->end()
            ->integerNode('graceful_stop_timeout')
                ->info('Max seconds a graceful stop (SIGTERM or SIGQUIT) may take before the workers are killed with SIGKILL.')
                ->min(1)
                ->defaultValue(30)
                ->end()
            ->integerNode('cache_warmup_timeout')
                ->info('Max seconds to wait for cache warmup in forked process. Can be overridden with WORKERMAN_CACHE_WARMUP_TIMEOUT env var.')
                ->min(1)
                ->defaultValue(30)
                ->end()
            ->integerNode('status_timeout')
                ->info('Max seconds to wait for status file generation after sending SIGIOT')
                ->defaultValue(5)
                ->end()
            ->scalarNode('event_loop')
                ->info('Event loop of all processes: "auto" (Workerman uses "event" when ext-event is loaded, else "select"), "select" or "event" (needs ext-event). Read at start and restart, not at reload.')
                ->defaultValue(EventLoop::Auto->value)
                ->treatNullLike(EventLoop::Auto->value)
                ->validate()
                    ->ifNotInArray([...array_column(EventLoop::cases(), 'value'), '', null])
                    ->thenInvalid('Invalid "event_loop" value %s. Allowed values: "auto", "select", "event".')
                ->end()
                ->end()
            ->scalarNode('pid_file')
                ->info('File to store master process PID')
                ->cannotBeEmpty()
                ->defaultValue('%kernel.project_dir%/var/run/workerman.pid')
                ->end()
            ->scalarNode('log_file')
                ->info('Log file. Must be a regular file path: Workerman appends to it with file_put_contents() and calls filesize(), so stream paths such as /dev/stderr and php://stderr produce a warning on every line. Run the server in the foreground to send logs to stdout.')
                ->cannotBeEmpty()
                ->defaultValue('%kernel.project_dir%/var/log/workerman.log')
                ->validate()
                    ->ifTrue(static fn(mixed $value): bool => is_string($value) && LogFilePath::isStreamPath($value))
                    ->thenInvalid('The "log_file" option cannot be a stream path. Run the server in the foreground to send logs to stdout, or use a regular file. See https://github.com/crazy-goat/workerman-bundle/issues/985.')
                ->end()
                ->end()
            ->integerNode('log_file_max_size')
                ->info('Max size of the log file in bytes (Worker::$logFileMaxSize). A bigger file loses its older half. 0 never cuts the file: use logrotate then. Default: null, the value of Workerman (10485760) or of your application.')
                ->min(0)
                ->defaultNull()
                ->beforeNormalization()
                    ->ifNull()
                    ->thenUnset()
                    ->end()
                ->end()
            ->scalarNode('stdout_file')
                ->info('File to write all output (echo var_dump, etc.) to when server is running as daemon')
                ->cannotBeEmpty()
                ->defaultValue('%kernel.project_dir%/var/log/workerman.stdout.log')
                ->end()
            ->integerNode('max_package_size')
                ->info('Max package size can be received')
                ->defaultValue(10 * 1024 * 1024)
                ->end()
            ->integerNode('max_send_buffer_size')
                ->info('Max bytes that a connection keeps to send later (TcpConnection::$defaultMaxSendBufferSize). Default: null, the value of Workerman (1 MB) or of your application. You can only raise it.')
                ->min(SocketContext::MIN_SEND_BUFFER_SIZE)
                ->defaultNull()
                ->beforeNormalization()
                    ->ifNull()
                    ->thenUnset()
                    ->end()
                ->end()
            ->integerNode('connection_timeout')
                ->info('Max seconds to wait for a complete request before closing the connection. Protects against slowloris-style attacks where a client sends data very slowly. Set to 0 to disable the timeout.')
                ->min(0)
                ->defaultValue(120)
                ->end()
            ->integerNode('keepalive_timeout')
                ->info('Max seconds to keep an idle keep-alive connection open before closing it. Set to 0 to disable the timeout.')
                ->min(0)
                ->defaultValue(30)
                ->end()
            ->integerNode('response_chunk_size')
                ->info('Streamed response chunk size in bytes. Values below 8192 are raised to 8192; 0 and negative values are rejected.')
                ->min(1)
                ->defaultValue(8192)
                ->end()
            ->arrayNode('trusted_hosts')
                ->info('A list of regular expression patterns that match trusted hostnames. When configured, requests with a Host header that does not match any pattern are rejected with SuspiciousOperationException. Each pattern is a regex without delimiters (e.g., "^example\\.com$"). Leave empty to accept all hosts (default).')
                ->prototype('scalar')->end()
                ->defaultValue([])
                ->end();
    }

    private function configureSchedulerNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('scheduler')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')
                        ->info('Set to false on a replica that must not run scheduled tasks. Read at start and restart.')
                        ->defaultTrue()
                        ->end()
                    ->scalarNode('lock_factory')
                        ->info('Service ID of a Symfony LockFactory with a store that all replicas share, for tasks with lock: "shared" (needs symfony/lock).')
                        ->defaultNull()
                        ->end()
                    ->end()
                ->end();
    }

    private function configureProcessesNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('processes')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')
                        ->info('Set to false on a replica that must not run supervised processes. Read at start and restart.')
                        ->defaultTrue()
                        ->end()
                    ->end()
                ->end();
    }

    private function configureWarmNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('warm')
                ->info('IDs of services that each HTTP worker builds when it starts, before the first request. Private services work too.')
                ->prototype('scalar')->cannotBeEmpty()->end()
                ->defaultValue([])
                ->end();
    }

    private function configureIntegrationsNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('integrations')
                ->info('Optional per-request handling for libraries. Each one is added only when its bundle is installed.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('doctrine')
                        ->info('Needs doctrine/doctrine-bundle. Rolls back transactions that a request left open and closes dead DBAL connections.')
                        ->canBeDisabled()
                        ->children()
                            ->integerNode('check_interval')
                                ->info('Check an open connection with one query before a request when the last check is this many seconds old. 0 checks before each request.')
                                ->min(0)
                                ->defaultValue(30)
                                ->end()
                            ->end()
                        ->end()
                    ->booleanNode('sentry')
                        ->info('Needs sentry/sentry-symfony. Gives each HTTP request its own Sentry scope and flushes the client before a process ends.')
                        ->defaultTrue()
                        ->end()
                    ->booleanNode('opentelemetry')
                        ->info('Needs open-telemetry/sdk. Sends the spans of the global tracer provider before a worker or a task process ends.')
                        ->defaultTrue()
                        ->end()
                ->end()
            ->end();
    }

    private function configureXSendfileNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('x_sendfile')
                ->info('Send a file for a response with an X-Sendfile or X-Accel-Redirect header. Read the security note in docs/security.md first.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')
                        ->defaultFalse()
                        ->end()
                    ->enumNode('header')
                        ->info('The response header. For both names the value is an absolute file system path.')
                        ->values(['X-Sendfile', 'X-Accel-Redirect'])
                        ->defaultValue('X-Sendfile')
                        ->end()
                    ->arrayNode('roots')
                        ->info('Absolute directories. The server sends only files under them.')
                        ->prototype('scalar')->end()
                        ->defaultValue([])
                        ->end()
                ->end()
                ->validate()
                    ->ifTrue(static fn(array $options): bool => $options['enabled'] === true && $options['roots'] === [])
                    ->thenInvalid('The "x_sendfile.roots" option must not be empty when "x_sendfile.enabled" is true.')
                ->end()
            ->end();
    }

    private function configureMetricsNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('metrics')
                ->info('A Prometheus endpoint "/metrics" in a process of its own. It has no access control, so keep it on a local address. See docs/metrics.md.')
                ->canBeEnabled()
                ->children()
                    ->scalarNode('listen')
                        ->info('"host:port" of the endpoint.')
                        ->defaultValue('127.0.0.1:9100')
                        ->validate()
                            ->ifTrue(static fn(mixed $value): bool => $value !== '' && (!\is_string($value) || !MetricsEndpoint::isAddress($value)))
                            ->thenInvalid('Invalid "metrics.listen" %s. Use "host:port", for example "127.0.0.1:9100".')
                            ->end()
                        ->end()
                    ->end()
                ->validate()
                    ->ifTrue(static fn(array $options): bool => $options['enabled'] === true && $options['listen'] === '')
                    ->thenInvalid('The "metrics.listen" option must not be empty when "metrics.enabled" is true.')
                    ->end()
            ->end();
    }

    private function configureRestartNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('restart')
                ->info('Restart backoff for supervised processes and for HTTP workers that exit fast (for example when the kernel boot fails). Set delay to 0 to turn it off.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode('delay')
                        ->info('Seconds to wait before starting a process again after a fast failure. The wait doubles after each failure. 0 turns the backoff off.')
                        ->min(0)
                        ->defaultValue(0)
                        ->end()
                    ->integerNode('max_delay')
                        ->info('The longest wait between restarts, in seconds. Values below delay are raised to delay.')
                        ->min(0)
                        ->defaultValue(60)
                        ->end()
                    ->integerNode('max_failures')
                        ->info('After this many fast failures, write one "unhealthy" log line per worker slot. 0 turns the log line off.')
                        ->min(0)
                        ->defaultValue(10)
                        ->end()
                    ->integerNode('healthy_after')
                        ->info('A run at least this many seconds long resets the failure counter. 0 treats every start as healthy and disables the backoff.')
                        ->min(0)
                        ->defaultValue(30)
                        ->end()
                ->end()
            ->end();
    }

    private function configureMessengerNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('messenger')
                ->info('Symfony Messenger consumers. Each item starts its own processes, which run "messenger:consume". Needs symfony/messenger.')
                ->arrayPrototype()
                    ->beforeNormalization()
                        ->ifArray()
                        ->then($this->withoutNullValues(...))
                        ->end()
                    ->children()
                        ->arrayNode('transports')
                            ->info('Transport names from framework.messenger.transports, in order of priority.')
                            ->isRequired()
                            ->requiresAtLeastOneElement()
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->end()
                        ->integerNode('processes')
                            ->info('Number of consumer processes. 0 starts none.')
                            ->min(0)
                            ->defaultValue(1)
                            ->end()
                        ->integerNode('limit')
                            ->info('Like --limit: the process ends after this number of messages, then it starts again.')
                            ->min(1)
                            ->defaultNull()
                            ->end()
                        ->scalarNode('memory_limit')
                            ->info('Like --memory-limit: a number of bytes or a value like "128M".')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn(mixed $value): bool => $value !== '' && !ConsumerConfig::isMemoryLimit($value))
                                ->thenInvalid('Invalid "memory_limit" value %s. Use a number of bytes or a value like "128M".')
                                ->end()
                            ->end()
                        ->integerNode('time_limit')
                            ->info('Like --time-limit: seconds after which the process ends, then it starts again.')
                            ->min(1)
                            ->defaultNull()
                            ->end()
                        ->integerNode('failure_limit')
                            ->info('Like --failure-limit: the process ends after this number of failed messages.')
                            ->min(1)
                            ->defaultNull()
                            ->end()
                        ->integerNode('sleep')
                            ->info('Like --sleep: seconds to wait when the transports are empty. Default of Messenger: 1.')
                            ->min(0)
                            ->defaultNull()
                            ->end()
                        ->scalarNode('bus')
                            ->info('Like --bus: the bus for the received messages.')
                            ->defaultNull()
                            ->end()
                        ->arrayNode('queues')
                            ->info('Like --queues: consume only from these queues of the transports.')
                            ->scalarPrototype()->end()
                            ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function configureServersNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('servers')
                ->prototype('array')
                    ->addDefaultsIfNotSet()
                    ->beforeNormalization()
                        ->ifArray()
                        ->then(static fn(array $server): array => array_filter(
                            $server,
                            static fn(mixed $value, string|int $key): bool => $value !== null || !\in_array($key, ['processes', 'body_size_cap', 'max_connections'], true),
                            \ARRAY_FILTER_USE_BOTH,
                        ))
                    ->end()
                    ->children()
                        ->scalarNode('name')
                            ->info('Server process name')
                            ->isRequired()
                            ->cannotBeEmpty()
                            ->end()
                        ->scalarNode('listen')
                            ->info('Listen address. Supported protocols: http://, https://, http+unix:// (HTTP on a Unix socket, with an absolute path)')
                            ->defaultNull()
                            ->example('http://0.0.0.0:80')
                            ->end()
                        ->scalarNode('socket_mode')
                            ->info('Only for http+unix://. File mode of the socket, a string with an octal number. Default: "0660".')
                            ->defaultNull()
                            ->end()
                        ->scalarNode('socket_user')
                            ->info('Only for http+unix://. Owner of the socket file. A different user than the current one needs root. Default: the "user" option when root starts the server, else the current user.')
                            ->defaultNull()
                            ->end()
                        ->scalarNode('socket_group')
                            ->info('Only for http+unix://. Group of the socket file. Without root, you can use only a group of the current user. Default: the "group" option when root starts the server, else the group that the system gives.')
                            ->defaultNull()
                            ->end()
                        ->scalarNode('local_cert')
                            ->info('Path to local certificate file on filesystem')
                            ->defaultNull()
                            ->end()
                        ->scalarNode('local_pk')
                            ->info('Path to local private key file on filesystem')
                            ->defaultNull()
                            ->end()
                        ->append($this->sslOptionsNode())
                        ->append($this->socketNode())
                        ->integerNode('processes')
                            ->info('Number of webserver worker processes. Default: number of CPUs * 2. The container CPU limit is respected.')
                            ->min(1)
                            ->defaultNull()
                            ->end()
                        ->booleanNode('reuse_port')
                            ->info('Set whether the current worker enables the reuse of listening ports (SO_REUSEPORT).')
                            ->defaultFalse()
                            ->end()
                        ->integerNode('body_size_cap')
                            ->info('Per-server max request body size in bytes. Overrides the global max_package_size for this server. Useful to tighten limits on specific endpoints.')
                            ->min(1)
                            ->defaultNull()
                            ->end()
                        ->integerNode('max_connections')
                            ->info('Max open connections of one worker of this server. A full worker accepts no new connection until one closes. Default: null (no limit).')
                            ->min(1)
                            ->defaultNull()
                            ->end()
                        ->arrayNode('proxy_protocol')
                            ->info('Read the PROXY protocol header (v1 and v2) that a TCP load balancer sends before the request. Only for http://. See docs/http-server.md#proxy-protocol.')
                            ->canBeEnabled()
                            ->children()
                                ->variableNode('trusted_sources')
                                    ->info('IP addresses and CIDR ranges of the load balancers. Required. The server closes every other connection.')
                                    ->defaultValue([])
                                    ->end()
                                ->end()
                            ->end()
                        ->integerNode('max_execution_time')
                            ->info('Max seconds for one request. A worker with a longer request answers 503 (or closes the connection) and exits. 0 (default) means no limit. Needs pcntl. See docs/configuration.md#max-execution-time.')
                            ->min(0)
                            ->defaultValue(0)
                            ->end()
                        ->integerNode('hard_execution_time')
                            ->info('Max seconds for one request, checked by the master. A worker with a longer request gets SIGKILL, also when PHP cannot be interrupted. Must be more than max_execution_time when both are set. 0 (default) means no limit. See docs/configuration.md#hard-execution-time.')
                            ->min(0)
                            ->defaultValue(0)
                            ->end()
                        ->booleanNode('early_hints')
                            ->info('Send 103 Early Hints when a controller calls sendEarlyHints(). HTTP/1.1 only. Check your proxy before you turn it on.')
                            ->defaultFalse()
                            ->end()
                        ->scalarNode('health_check')
                            ->info('Path of the health check endpoint, for example "/_health". GET and HEAD on this path get 200, or 503 while the worker stops, without the application. Default: null (off).')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn(mixed $value): bool => $value !== null && $value !== '' && (!is_string($value) || preg_match('~^/[^\x00-\x20\x7f?#]+$~D', $value) !== 1))
                                ->thenInvalid('Invalid "health_check" path %s. It starts with "/", has more characters, and has no spaces, "?" or "#".')
                                ->end()
                            ->end()
                        ->arrayNode('access_log')
                            ->info('One log line for each request: time, client address, method, path, status, body bytes and milliseconds. A string is the short form of "path". Default: off.')
                            ->beforeNormalization()
                                ->ifString()
                                ->then(static fn(string $path): array => ['path' => $path])
                                ->end()
                            ->beforeNormalization()
                                ->ifTrue(static fn(mixed $value): bool => $value === false)
                                ->then(static fn(): array => ['path' => null])
                                ->end()
                            ->children()
                                ->scalarNode('path')
                                    ->info('A file path, or php://stdout or php://stderr in the foreground. Default: null (off).')
                                    ->defaultNull()
                                    ->end()
                                ->booleanNode('health_checks')
                                    ->info('Log the requests that "health_check" answers.')
                                    ->defaultTrue()
                                    ->end()
                                ->end()
                            ->end()
                        ->booleanNode('request_id')
                            ->info('Give each request an ID. The response header X-Request-Id, the access log and the Monolog records have it. The X-Request-Id of a trusted proxy is kept. Default: false. See docs/request-id.md.')
                            ->defaultFalse()
                            ->end()
                        ->booleanNode('serve_files')
                            ->info('Deprecated boolean switch enabling the legacy static file serving path configured by root_dir. Configure a StaticFilesMiddleware service instead.')
                            ->defaultFalse()
                            ->setDeprecated('workerman', '0.9.3', 'Will be removed in 1.0. Use the StaticFilesMiddleware instead. See docs/security.md#static-files-protection. The static_files.allowed_extensions allowlist no longer applies once you move to the middleware; configure the $allowedExtensions constructor argument instead.')
                            ->end()
                        ->scalarNode('root_dir')
                            ->info('Deprecated path to the public directory served when the legacy serve_files switch is enabled. Configure a StaticFilesMiddleware service instead.')
                            ->setDeprecated('workerman', '0.9.3', 'Will be removed in 1.0. Use the StaticFilesMiddleware instead. See docs/security.md#static-files-protection. The static_files.allowed_extensions allowlist no longer applies once you move to the middleware; configure the $allowedExtensions constructor argument instead.')
                            ->defaultNull()
                        ->example('%kernel.project_dir%/public')
                            ->end()
                        ->arrayNode('middlewares')
                            ->info('A list of service IDs to be used as middleware.')
                                ->prototype('scalar')->end()
                            ->end()
                        ->arrayNode('static_files')
                            ->info('Security configuration for the deprecated serve_files/root_dir static file serving path. A StaticFilesMiddleware registered as a service takes $allowedExtensions as a constructor argument instead.')
                            ->setDeprecated('workerman', '0.9.3', 'Will be removed in 1.0. Configure a StaticFilesMiddleware service with its $allowedExtensions constructor argument instead. See docs/security.md#static-files-protection. The static_files allowlist no longer applies once you use the middleware.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('allowed_extensions')
                                    ->info('List of allowed file extensions without leading dot (e.g. [css, js, png, jpg, svg, woff2, ico]). When set, only files with these extensions are served. Leave empty to serve any file.')
                                    ->prototype('scalar')->end()
                                    ->defaultValue([])
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->validate()
                        ->ifTrue(static fn(array $server): bool => $server['hard_execution_time'] > 0 && $server['hard_execution_time'] <= $server['max_execution_time'])
                        ->thenInvalid('"hard_execution_time" must be more than "max_execution_time" in the server %s.')
                        ->end()
                    ->end()
                ->end();
    }

    /**
     * @param mixed[] $options
     * @return mixed[]
     */
    private function withoutNullValues(#[\SensitiveParameter] array $options): array
    {
        return array_filter($options, static fn(mixed $value): bool => $value !== null);
    }

    private function socketNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('socket');
        $children = $node
            ->info('Options of the listening socket. See docs/http-server.md#socket-options.')
            ->beforeNormalization()
                ->ifArray()
                ->then($this->withoutNullValues(...))
            ->end()
            ->children();

        $children->integerNode('backlog')
            ->info('Length of the queue of connections that wait for a worker. The kernel limits it (Linux: net.core.somaxconn). Default: 102400, the value of Workerman.')
            ->min(1)
            ->max(SocketContext::MAX_BACKLOG);
        $children->booleanNode('ipv6_v6only')
            ->info('Only for an IPv6 address. true: a [::] listener accepts only IPv6. false: it also accepts IPv4. Default: the setting of the system.');

        return $node;
    }

    private function sslOptionsNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('ssl_options');
        $children = $node
            ->info('Only for https://. More options of the TLS context. See docs/security.md#more-tls-options.')
            ->beforeNormalization()
                ->ifArray()
                ->then($this->withoutNullValues(...))
            ->end()
            ->children();

        $notAString = static fn(mixed $value): bool => $value !== null && !\is_string($value);
        foreach ([
            'passphrase' => 'Passphrase of an encrypted local_pk. Use %env()% to keep it out of the config file.',
            'cafile' => 'PEM file with the CA certificates that sign the client certificates.',
            'ciphers' => 'OpenSSL cipher list for TLS 1.2 and older. It does not change the TLS 1.3 cipher suites.',
        ] as $name => $info) {
            $children->scalarNode($name)
                ->info($info)
                ->validate()
                    ->ifTrue($notAString)
                    ->thenInvalid(\sprintf('The "%s" option must be a string.', $name));
        }

        $children->booleanNode('verify_peer')
            ->info('Require a client certificate that a CA of "cafile" signed. Needs "cafile".');
        $children->booleanNode('disable_compression')
            ->info('Turn off TLS compression. OpenSSL 1.1 and newer never compress, so the value changes nothing.');
        $children->scalarNode('crypto_method')
            ->info('The minimum TLS version: TLSv1.2 or TLSv1.3.')
            ->validate()
                ->ifTrue(static fn(mixed $value): bool => !\in_array($value, [null, '', ...array_keys(SslContext::CRYPTO_METHODS)], true))
                ->thenInvalid('The "crypto_method" option is the minimum TLS version and must be "TLSv1.2" or "TLSv1.3".');

        return $node;
    }

    private function configureReloadStrategyNode(NodeBuilder $node): void
    {
        $reloadNode = $node->arrayNode('reload_strategy')
            ->info('Reload strategies configuration')
            ->addDefaultsIfNotSet();

        $children = $reloadNode->children();

        $this->configureExceptionStrategy($children);
        $this->configureMaxRequestsStrategy($children);
        $this->configureFileMonitorStrategy($children);
        $this->configureAlwaysStrategy($children);
        $this->configureMemoryStrategy($children);
        $this->configureTtlStrategy($children);
        $this->configureIdleTtlStrategy($children);

        $children->end();
        $reloadNode->end();
    }

    private function configureExceptionStrategy(NodeBuilder $node): void
    {
        $node
            ->arrayNode('exception')
                ->info('Reload worker each time that an exception is thrown during the request handling')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('active')
                        ->info('Is exception strategy active')
                        ->defaultTrue()
                        ->end()
                    ->arrayNode('allowed_exceptions')
                        ->info('List of allowed exceptions that do not trigger a reload')
                        ->prototype('scalar')->end()
                        ->defaultValue([
                            \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface::class,
                            'Symfony\Component\Serializer\Exception\ExceptionInterface',
                        ])
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function configureMaxRequestsStrategy(NodeBuilder $node): void
    {
        $node
            ->arrayNode('max_requests')
                ->info('Reload worker on every N request to prevent memory leaks')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('active')
                        ->info('Is max_requests strategy active')
                        ->defaultFalse()
                        ->end()
                    ->integerNode('requests')
                        ->info('Maximum number of requests after which the worker will be reloaded. Must be at least 1.')
                        ->min(1)
                        ->defaultValue(1000)
                        ->end()
                    ->integerNode('dispersion')
                        ->info('Prevent simultaneous restart of all workers (1000 requests and 20% dispersion will restart between 800 and 1000). Percent between 0 and 100; the worker reloads after requests minus dispersion percent at the earliest (100% dispersion allows a derived minimum of zero).')
                        ->min(0)
                        ->max(100)
                        ->defaultValue(20)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function configureFileMonitorStrategy(NodeBuilder $node): void
    {
        $node
            ->arrayNode('file_monitor')
                ->info('Reload all workers each time you change the code')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('active')
                        ->info('Is file_monitor strategy active')
                        ->defaultFalse()
                        ->end()
                    ->arrayNode('source_dir')
                        ->info('Directories and single files to watch')
                        ->prototype('scalar')->end()
                        ->defaultValue([
                            '%kernel.project_dir%/src',
                            '%kernel.project_dir%/config',
                            '%kernel.project_dir%/.env',
                            '%kernel.project_dir%/.env.local',
                            '%kernel.project_dir%/.env.local.php',
                            '%kernel.project_dir%/.env.%kernel.environment%',
                            '%kernel.project_dir%/.env.%kernel.environment%.local',
                        ])
                        ->end()
                    ->arrayNode('file_pattern')
                        ->info('File name patterns for the files inside the watched directories')
                        ->prototype('scalar')->end()
                        ->defaultValue([
                            '*.php',
                            '*.yaml',
                        ])
                        ->end()
                    ->integerNode('polling_interval')
                        ->info('Seconds between polling sweeps when the inotify extension is unavailable')
                        ->defaultValue(FileMonitorWatcher::DEFAULT_POLLING_INTERVAL)
                        ->min(1)
                        ->end()
                    ->integerNode('max_files_per_tick')
                        ->info('Maximum number of entries inspected per polling tick when the inotify extension is unavailable')
                        ->defaultValue(FileMonitorWatcher::DEFAULT_MAX_FILES_PER_TICK)
                        ->min(1)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function configureAlwaysStrategy(NodeBuilder $node): void
    {
        $node
            ->arrayNode('always')
                ->info('Reload worker after each request')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('active')
                        ->info('Is always strategy active')
                        ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function configureMemoryStrategy(NodeBuilder $node): void
    {
        $node
            ->arrayNode('memory')
                ->info('Reload worker when memory usage reaches a certain threshold')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('active')
                        ->info('Is memory strategy active')
                        ->defaultFalse()
                    ->end()
                    ->integerNode('limit')
                        ->info('Maximum emalloc\'ed memory (memory_get_usage(), not real usage) after which the worker will be reloaded')
                        ->defaultValue(134_217_728)
                    ->end()
                    ->integerNode('gc_limit')
                        ->info('Maximum memory usage after which gc_collect_cycles() attempts to free memory: synchronously when the reload threshold may be crossed, deferred to the next event-loop tick otherwise')
                        ->defaultValue(100_663_296)
                    ->end()
                    ->integerNode('gc_cooldown')
                        ->info('Minimum seconds between garbage collection attempts; a collection blocked by the cooldown leaves the reload verdict on the current memory reading')
                        ->defaultValue(60)
                    ->end()
                ->end()
            ->end();
    }

    private function configureTtlStrategy(NodeBuilder $node): void
    {
        $node
            ->arrayNode('ttl')
                ->info('Reload an HTTP worker after a time, also without requests')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('active')
                        ->info('Is ttl strategy active')
                        ->defaultFalse()
                        ->end()
                    ->integerNode('seconds')
                        ->info('Seconds after its start when a worker reloads. Must be at least 1.')
                        ->min(1)
                        ->defaultValue(3600)
                        ->end()
                    ->integerNode('jitter')
                        ->info('Each worker adds a random number of seconds from 0 to this value, so workers do not reload together.')
                        ->min(0)
                        ->defaultValue(0)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function configureIdleTtlStrategy(NodeBuilder $node): void
    {
        $node
            ->arrayNode('idle_ttl')
                ->info('Reload an HTTP worker that had no request for a time. A worker without a first request stays.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('active')
                        ->info('Is idle_ttl strategy active')
                        ->defaultFalse()
                        ->end()
                    ->integerNode('seconds')
                        ->info('Seconds without a request after which a worker reloads. Must be at least 1.')
                        ->min(1)
                        ->defaultValue(600)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function configureSfxNode(NodeBuilder $node): void
    {
        $node
            ->arrayNode('sfx')
                ->info('Configuration for the phpmicro SFX binary used in BIN mode')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('url')
                        ->info('Custom URL to download phpmicro.sfx from')
                        ->defaultNull()
                        ->end()
                    ->scalarNode('file')
                        ->info('Local path to an existing phpmicro.sfx binary')
                        ->defaultNull()
                        ->end()
                    ->scalarNode('sha256')
                        ->info('SHA-256 hex digest of the SFX binary. When set, the downloaded SFX is verified against it. Strongly recommended.')
                        ->defaultNull()
                        ->end()
                    ->booleanNode('allow_insecure')
                        ->info('Disable TLS peer verification when downloading the SFX. Off by default. Use only for local mirrors with self-signed certificates.')
                        ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function configureBuildNode(NodeBuilder $node): void
    {
        $buildNode = $node->arrayNode('build')
            ->info('PHAR and standalone binary build configuration')
            ->addDefaultsIfNotSet();

        $children = $buildNode->children();

        $children
            ->scalarNode('build_dir')
                ->info('Output directory for built artifacts')
                ->defaultValue('%kernel.project_dir%/build')
                ->end()
            ->scalarNode('kernel_class')
                ->info('Fully qualified class name of the Symfony Kernel (e.g. App\\Kernel)')
                ->defaultValue('App\\Kernel')
                ->end()
            ->scalarNode('phar_filename')
                ->info('Name of the generated PHAR file')
                ->defaultValue('app.phar')
                ->end()
            ->scalarNode('bin_filename')
                ->info('Name of the generated standalone binary')
                ->defaultValue('app.bin')
                ->end()
            ->scalarNode('bin_php_version')
                ->info('PHP version for the static PHP binary (phpmicro.sfx). Default: current PHP version')
                ->defaultNull()
                ->end();

        $this->configureSfxNode($children);

        $children
            ->arrayNode('exclude_patterns')
                ->info('Additional regex patterns for files to exclude from the PHAR (added on top of built-in defaults). Note: .env* files at project root and tests/, var/, build/, .git/, .github/, docs/ are always excluded.')
                ->prototype('scalar')->end()
                ->defaultValue([])
                ->end()
            ->arrayNode('exclude_files')
                ->info('Specific files to exclude from the PHAR (relative to project root)')
                ->prototype('scalar')->end()
                ->defaultValue([])
                ->end()
            ->scalarNode('custom_ini')
                ->info('Custom php.ini directives for the standalone binary (BIN mode only)')
                ->defaultNull()
                ->end();

        $children->end();
        $buildNode->end();
    }
}
