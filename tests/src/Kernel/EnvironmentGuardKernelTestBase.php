<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\environment_guard\FakeEnvironmentVariables;
use Drupal\Tests\environment_guard\Traits\EnvironmentGuardTestTrait;

/**
 * Base for Environment Guard kernel tests.
 *
 * The process environment is replaced with a fake, so tests behave the same
 * inside DDEV, on drupal.org CI or anywhere else.
 */
abstract class EnvironmentGuardKernelTestBase extends KernelTestBase {

  use EnvironmentGuardTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'environment_guard', 'environment_guard_test'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('environment_guard.variables', FakeEnvironmentVariables::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    FakeEnvironmentVariables::$values = [];
    parent::setUp();
    $this->installSchema('environment_guard', ['environment_guard_activity']);
    $this->installConfig(['system', 'environment_guard']);
    $this->setEnvironment('development', 'dev');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    FakeEnvironmentVariables::$values = [];
    parent::tearDown();
  }

}
