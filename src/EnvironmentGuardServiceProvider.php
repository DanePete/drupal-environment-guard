<?php

declare(strict_types=1);

namespace Drupal\environment_guard;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\environment_guard\Hook\PaymentGatewayHooks;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wires the parts that depend on other services' definitions.
 */
final class EnvironmentGuardServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    $modules = $container->getParameter('container.modules');
    $commerce = is_array($modules) && isset($modules['commerce_payment']);

    // The gateway presave hook needs the override when there is one. The
    // hook class is defined here, so the hook collector keeps this
    // definition instead of autowiring a service that may not exist.
    $hooks = new Definition(PaymentGatewayHooks::class, [$commerce ? new Reference('environment_guard.payment_gateway_overrides') : NULL]);
    $hooks->setPublic(TRUE);
    $container->setDefinition(PaymentGatewayHooks::class, $hooks);
    if (!$commerce) {
      return;
    }
    // Only with commerce_payment, so sites without Commerce carry no extra
    // override. The closures keep the policy and the plugin manager from
    // being built when any other configuration is loaded, and break the
    // config.factory -> override -> config.factory cycle.
    $definition = new Definition(PaymentGatewayOverrides::class, [
      new ServiceClosureArgument(new Reference('environment_guard.policy_resolver')),
      new ServiceClosureArgument(new Reference('plugin.manager.commerce_payment_gateway')),
      new Reference('config.storage'),
      new Reference('environment_guard.environment_resolver'),
      new ServiceClosureArgument(new Reference('logger.channel.environment_guard')),
    ]);
    if (isset($modules['key'])) {
      // Key can supply credentials through its own configuration override
      // or by reference; the guard has to see those values to judge them.
      $definition->addMethodCall('setKeyServices', [
        new ServiceClosureArgument(new Reference('key.repository')),
        new ServiceClosureArgument(new Reference('key.config_override')),
      ]);
    }
    // A high priority so other module overrides cannot undo test mode.
    $definition->addTag('config.factory.override', ['priority' => 100]);
    // Public, so the post-clone check and tests can ask it directly.
    $definition->setPublic(TRUE);
    $container->setDefinition('environment_guard.payment_gateway_overrides', $definition);
  }

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if (!$container->hasDefinition('cron')) {
      return;
    }
    // Hand core's cron service the filtering module handler. Matching the
    // argument by reference rather than position keeps working if the
    // argument order changes, and changes nothing if another module swapped
    // the cron service for one that does not take the module handler.
    $definition = $container->getDefinition('cron');
    foreach ($definition->getArguments() as $key => $argument) {
      if ($argument instanceof Reference && (string) $argument === 'module_handler') {
        $definition->replaceArgument($key, new Reference('environment_guard.cron_module_handler'));
        $container->setParameter('environment_guard.cron_guard_attached', TRUE);
        return;
      }
    }
  }

}
