<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Cron;

use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;

/**
 * The module handler core's cron service sees.
 *
 * Core 11.4 has no runtime switch for one hook implementation. #[RemoveHook]
 * and the deprecated hook_module_implements_alter() act when the container
 * is built, and the result is stored in the database ("hook_data" key-value
 * and the cached container), so a database cloned from production would
 * carry production's decision. Instead, Environment Guard hands the cron
 * service this proxy in place of the module handler (see
 * EnvironmentGuardServiceProvider). It filters hook_cron() implementations as
 * they are invoked and passes every other call straight through, so core's
 * Cron class runs unchanged: its lock, logging, timers and error handling
 * all still apply.
 */
final class CronModuleHandler implements ModuleHandlerInterface {

  /**
   * Constructs a CronModuleHandler.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $inner
   *   The real module handler.
   * @param \Drupal\environment_guard\Cron\CronGate $gate
   *   The cron gate.
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   */
  public function __construct(
    protected ModuleHandlerInterface $inner,
    protected CronGate $gate,
    protected ActivityRecorder $activity,
    protected EnvironmentResolverInterface $environmentResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function invokeAllWith(string $hook, callable $callback): void {
    if ($hook !== 'cron') {
      $this->inner->invokeAllWith($hook, $callback);
      return;
    }
    $this->inner->invokeAllWith($hook, function (callable $listener, string $module) use ($callback): void {
      if ($this->gate->skipsModule($module)) {
        $this->activity->record(
          ActivityRecorder::CRON_SKIPPED,
          $module,
          $this->environmentResolver->getEnvironment(),
          'Skipped hook_cron() of @item on the @environment environment.',
        );
        return;
      }
      $callback($listener, $module);
    });
  }

  /**
   * {@inheritdoc}
   */
  public function load($name): bool {
    return $this->inner->load($name);
  }

  /**
   * {@inheritdoc}
   */
  public function loadAll(): void {
    $this->inner->loadAll();
  }

  /**
   * {@inheritdoc}
   */
  public function isLoaded(): bool {
    return $this->inner->isLoaded();
  }

  /**
   * {@inheritdoc}
   */
  public function reload(): void {
    $this->inner->reload();
  }

  /**
   * {@inheritdoc}
   */
  public function getModuleList(): array {
    return $this->inner->getModuleList();
  }

  /**
   * {@inheritdoc}
   */
  public function getModule($name): Extension {
    return $this->inner->getModule($name);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, \Drupal\Core\Extension\Extension> $module_list
   *   The modules.
   */
  public function setModuleList(array $module_list = []): void {
    $this->inner->setModuleList($module_list);
  }

  /**
   * {@inheritdoc}
   *
   * @param string $name
   *   The module name.
   * @param string $path
   *   The module path.
   *
   * @deprecated in drupal:11.2.0 and is removed from drupal:12.0.0. There is
   *   no direct replacement. Delegated only to satisfy the 11.x interface.
   *
   * @see https://www.drupal.org/node/3491200
   */
  public function addModule($name, $path): void {
    $this->callRemoved('addModule', [$name, $path]);
  }

  /**
   * {@inheritdoc}
   *
   * @param string $name
   *   The profile name.
   * @param string $path
   *   The profile path.
   *
   * @deprecated in drupal:11.2.0 and is removed from drupal:12.0.0. There is
   *   no direct replacement. Delegated only to satisfy the 11.x interface.
   *
   * @see https://www.drupal.org/node/3491200
   */
  public function addProfile($name, $path): void {
    $this->callRemoved('addProfile', [$name, $path]);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, \Drupal\Core\Extension\Extension> $modules
   *   The modules.
   *
   * @return array<string, \Drupal\Core\Extension\Extension>
   *   The modules with dependency information.
   */
  public function buildModuleDependencies(array $modules): array {
    return $this->inner->buildModuleDependencies($modules);
  }

  /**
   * {@inheritdoc}
   */
  public function moduleExists($module): bool {
    return $this->inner->moduleExists($module);
  }

  /**
   * {@inheritdoc}
   *
   * @deprecated in drupal:11.3.0 and is removed from drupal:13.0.0. There is
   *   no replacement. Delegated only to satisfy the interface.
   *
   * @see https://www.drupal.org/node/3536432
   */
  public function loadAllIncludes($type, $name = NULL): void {
    $this->inner->loadAllIncludes($type, $name);
  }

  /**
   * {@inheritdoc}
   */
  public function loadInclude($module, $type, $name = NULL): string|false {
    return $this->inner->loadInclude($module, $type, $name);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   Hook information.
   *
   * @deprecated in drupal:11.1.0 and is removed from drupal:12.0.0. Not
   *   needed any more. Delegated only to satisfy the 11.x interface.
   *
   * @see https://www.drupal.org/node/3442349
   */
  public function getHookInfo(): array {
    $info = $this->callRemoved('getHookInfo', []);
    return is_array($info) ? $info : [];
  }

  /**
   * {@inheritdoc}
   *
   * @deprecated in drupal:11.1.0 and is removed from drupal:12.0.0. Not
   *   needed any more. Delegated only to satisfy the 11.x interface.
   *
   * @see https://www.drupal.org/node/3442349
   */
  public function writeCache(): void {
    $this->callRemoved('writeCache', []);
  }

  /**
   * {@inheritdoc}
   */
  public function resetImplementations(): void {
    $this->inner->resetImplementations();
  }

  /**
   * {@inheritdoc}
   */
  public function hasImplementations(string $hook, $modules = NULL): bool {
    return $this->inner->hasImplementations($hook, $modules);
  }

  /**
   * {@inheritdoc}
   *
   * @param string $module
   *   The module.
   * @param string $hook
   *   The hook.
   * @param array<mixed> $args
   *   Arguments.
   */
  public function invoke($module, $hook, array $args = []): mixed {
    return $this->inner->invoke($module, $hook, $args);
  }

  /**
   * {@inheritdoc}
   *
   * @param string $hook
   *   The hook.
   * @param array<mixed> $args
   *   Arguments.
   *
   * @return array<mixed>
   *   The merged results.
   */
  public function invokeAll($hook, array $args = []): array {
    return $this->inner->invokeAll($hook, $args);
  }

  /**
   * {@inheritdoc}
   *
   * @param string $description
   *   The deprecation description.
   * @param string $module
   *   The module.
   * @param string $hook
   *   The hook.
   * @param array<mixed> $args
   *   Arguments.
   */
  public function invokeDeprecated($description, $module, $hook, array $args = []): mixed {
    return $this->inner->invokeDeprecated($description, $module, $hook, $args);
  }

  /**
   * {@inheritdoc}
   *
   * @param string $description
   *   The deprecation description.
   * @param string $hook
   *   The hook.
   * @param array<mixed> $args
   *   Arguments.
   *
   * @return array<mixed>
   *   The merged results.
   */
  public function invokeAllDeprecated($description, $hook, array $args = []): array {
    return $this->inner->invokeAllDeprecated($description, $hook, $args);
  }

  /**
   * {@inheritdoc}
   *
   * @param string|array<string> $type
   *   The alter type or types.
   * @param mixed $data
   *   The data to alter.
   * @param mixed $context1
   *   Context.
   * @param mixed $context2
   *   Context.
   */
  public function alter($type, &$data, &$context1 = NULL, &$context2 = NULL): void {
    $this->inner->alter($type, $data, $context1, $context2);
  }

  /**
   * {@inheritdoc}
   *
   * @param string $description
   *   The deprecation description.
   * @param string|array<string> $type
   *   The alter type or types.
   * @param mixed $data
   *   The data to alter.
   * @param mixed $context1
   *   Context.
   * @param mixed $context2
   *   Context.
   */
  public function alterDeprecated($description, $type, &$data, &$context1 = NULL, &$context2 = NULL): void {
    $this->inner->alterDeprecated($description, $type, $data, $context1, $context2);
  }

  /**
   * {@inheritdoc}
   */
  public function getModuleDirectories(): array {
    return $this->inner->getModuleDirectories();
  }

  /**
   * {@inheritdoc}
   *
   * @param string $module
   *   The module name.
   *
   * @deprecated in drupal:10.3.0 and is removed from drupal:12.0.0. Use
   *   \Drupal::service('extension.list.module')->getName($module) instead.
   *   Delegated only to satisfy the 11.x interface.
   *
   * @see https://www.drupal.org/node/3310017
   */
  public function getName($module): string {
    $name = $this->callRemoved('getName', [$module]);
    return is_string($name) ? $name : (string) $module;
  }

  /**
   * Calls a module handler method that Drupal 12 removed.
   *
   * These methods exist only to satisfy the 11.x interface. Drupal 12's
   * interface no longer has them, so nothing calls them there; if something
   * did, it gets a clear error instead of a fatal one.
   *
   * @param string $method
   *   The method name.
   * @param list<mixed> $arguments
   *   The arguments.
   */
  private function callRemoved(string $method, array $arguments): mixed {
    if (!method_exists($this->inner, $method)) {
      throw new \BadMethodCallException(sprintf('ModuleHandlerInterface::%s() does not exist in this version of Drupal.', $method));
    }
    return $this->inner->{$method}(...$arguments);
  }

}
