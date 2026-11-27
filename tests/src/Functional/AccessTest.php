<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests access to every Environment Guard route.
 */
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class AccessTest extends EnvironmentGuardBrowserTestBase {

  /**
   * Each route: anonymous and unprivileged users are refused.
   */
  #[DataProvider('providerRoutes')]
  public function testAccess(string $path, string $permission): void {
    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'administer site configuration']));
    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogout();

    $this->drupalLogin($this->drupalCreateUser([$permission]));
    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Data for testAccess().
   *
   * @return array<string, array{string, string}>
   *   Path and the permission that grants it.
   */
  public static function providerRoutes(): array {
    return [
      'report' => ['/admin/reports/environment-guard', 'view environment guard report'],
      'settings' => ['/admin/config/development/environment-guard', 'administer environment guard'],
      'reset activity' => ['/admin/reports/environment-guard/reset-activity', 'administer environment guard'],
      'acknowledge' => ['/admin/reports/environment-guard/acknowledge', 'administer environment guard'],
    ];
  }

  /**
   * Viewing the report does not grant changing anything.
   */
  public function testReportPermissionIsReadOnly(): void {
    $this->drupalLogin($this->drupalCreateUser(['view environment guard report']));
    $this->drupalGet('/admin/reports/environment-guard');
    $this->assertSession()->linkNotExists('Change the policy');
    foreach ([
      '/admin/config/development/environment-guard',
      '/admin/reports/environment-guard/reset-activity',
      '/admin/reports/environment-guard/acknowledge',
    ] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }
  }

  /**
   * Both permissions are marked as restricted.
   */
  public function testPermissionsAreRestricted(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertTrue($permissions['administer environment guard']['restrict access']);
    $this->assertTrue($permissions['view environment guard report']['restrict access']);
  }

}
