<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\DependencyInjection\ApcuPoolPass;
use CrazyGoat\WorkermanBundle\DependencyInjection\ConfigurationTreeBuilder;
use CrazyGoat\WorkermanBundle\DependencyInjection\DebugStatePass;
use CrazyGoat\WorkermanBundle\DependencyInjection\IntegrationsPass;
use CrazyGoat\WorkermanBundle\DependencyInjection\MessengerConsumersPass;
use CrazyGoat\WorkermanBundle\DependencyInjection\MiddlewareInterfacePass;
use CrazyGoat\WorkermanBundle\DependencyInjection\RouteCachePass;
use CrazyGoat\WorkermanBundle\DependencyInjection\ServicesConfigurator;
use CrazyGoat\WorkermanBundle\DependencyInjection\StaticRootsCompilerPass;
use CrazyGoat\WorkermanBundle\DependencyInjection\WorkermanCompilerPass;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * @phpstan-import-type ServerConfig from \CrazyGoat\WorkermanBundle\Worker\ServerWorker
 */
final class WorkermanBundle extends AbstractBundle
{
    public function __construct(
        private readonly ConfigurationTreeBuilder $configurationTreeBuilder = new ConfigurationTreeBuilder(),
        private readonly ServicesConfigurator $servicesConfigurator = new ServicesConfigurator(),
    ) {
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $this->configurationTreeBuilder->configure($definition);
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new WorkermanCompilerPass());
        $container->addCompilerPass(new RouteCachePass());
        $container->addCompilerPass(new IntegrationsPass());
        $container->addCompilerPass(new MiddlewareInterfacePass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new StaticRootsCompilerPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new MessengerConsumersPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new DebugStatePass(), PassConfig::TYPE_AFTER_REMOVING);
        $container->addCompilerPass(new ApcuPoolPass(), PassConfig::TYPE_AFTER_REMOVING);
    }

    /**
     * @param array{
     *     runtime_dir?: string,
     *     user?: string|null,
     *     group?: string|null,
     *     stop_timeout?: int,
     *     graceful_sigterm?: bool,
     *     graceful_stop_timeout?: int,
     *     cache_warmup_timeout: int,
     *     status_timeout?: int,
     *     event_loop?: string|null,
     *     pid_file?: string,
     *     log_file?: string,
     *     log_file_max_size?: int|null,
     *     stdout_file?: string,
     *     max_package_size?: int,
     *     connection_timeout?: int,
     *     keepalive_timeout?: int,
     *     response_chunk_size?: int,
     *     warm?: list<string>,
     *     trusted_hosts?: list<string>,
     *     x_sendfile: array{enabled: bool, header: string, roots: list<string>},
     *     scheduler?: array{enabled?: bool, lock_factory?: string|null},
     *     processes?: array{enabled?: bool},
     *     restart?: array{
     *         delay?: int,
     *         max_delay?: int,
     *         max_failures?: int,
     *         healthy_after?: int,
     *     },
     *     servers?: list<ServerConfig>,
     *     messenger?: list<array<string, mixed>>,
     *     reload_strategy?: array{
     *         exception?: array{active?: bool, allowed_exceptions?: list<string>},
     *         max_requests?: array{active?: bool, requests?: int, dispersion?: int},
     *         file_monitor?: array{
     *             active?: bool,
     *             source_dir?: list<string>,
     *             file_pattern?: list<string>,
     *             polling_interval?: int,
     *             max_files_per_tick?: int,
     *         },
     *         always?: array{active?: bool},
     *         memory?: array{
     *             active?: bool,
     *             limit?: int,
     *             gc_limit?: int,
     *             gc_cooldown?: int,
     *         },
     *         ttl?: array{active?: bool, seconds?: int, jitter?: int},
     *         idle_ttl?: array{active?: bool, seconds?: int},
     *     },
     *     build?: array{
     *         build_dir?: string,
     *         kernel_class?: string,
     *         phar_filename?: string,
     *         bin_filename?: string,
     *         bin_php_version?: string|null,
     *         sfx?: array{
     *             url?: string|null,
     *             file?: string|null,
     *             sha256?: string|null,
     *             allow_insecure?: bool,
     *         },
     *         exclude_patterns?: list<string>,
     *         exclude_files?: list<string>,
     *         custom_ini?: string|null,
     *     },
     * } $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $this->servicesConfigurator->configure($config, $builder);

        $timeout = $config['cache_warmup_timeout'];
        $envOverride = CacheWarmupTimeoutConfig::readEnvRaw();
        if ($envOverride !== null) {
            $timeout = CacheWarmupTimeoutConfig::parseEnvRaw($envOverride);
        }

        CacheWarmupTimeoutConfig::set($timeout);
    }
}
