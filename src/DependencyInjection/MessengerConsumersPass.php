<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use CrazyGoat\WorkermanBundle\Messenger\ConsumerConfig;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class MessengerConsumersPass implements CompilerPassInterface
{
    private const COMMAND = 'console.command.messenger_consume_messages';

    public function process(ContainerBuilder $container): void
    {
        $configLoader = $container->getDefinition('workerman.config_loader');
        $entries = [];
        foreach ($configLoader->getMethodCalls() as [$method, $arguments]) {
            if ($method === 'setWorkermanConfig' && is_array($arguments[0]['messenger'] ?? null)) {
                $entries = array_values($arguments[0]['messenger']);
            }
        }

        if ($entries === [] || !$container->hasDefinition(self::COMMAND)) {
            return;
        }

        $receivers = $container->getDefinition(self::COMMAND)->getArgument(4);
        $receivers = array_values(array_filter(is_array($receivers) ? $receivers : [], is_string(...)));

        foreach ($entries as $index => $entry) {
            $this->assertKnown($container, $index, is_array($entry) ? ($entry['transports'] ?? []) : [], $receivers);
        }

        $configLoader->addMethodCall('setMessengerReceivers', [$receivers]);
    }

    /**
     * @param list<string> $receivers
     */
    private function assertKnown(ContainerBuilder $container, int $index, mixed $transports, array $receivers): void
    {
        foreach (is_array($transports) ? $transports : [] as $transport) {
            if (!is_string($transport)) {
                continue;
            }

            $usedEnvs = [];
            $container->resolveEnvPlaceholders($transport, null, $usedEnvs);
            if (($usedEnvs ?? []) === [] && !in_array($transport, $receivers, true)) {
                throw new InvalidArgumentException(ConsumerConfig::unknownTransport($index, $transport, $receivers));
            }
        }
    }
}
