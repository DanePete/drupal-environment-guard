<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings form in a real browser.
 *
 * Fields appear only when the choice they belong to is made, the current
 * environment's tab opens first, and the form works from the keyboard.
 */
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class SettingsFormStatesTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['environment_guard', 'environment_guard_test'];

  /**
   * {@inheritdoc}
   *
   * Replaced in setUp() by core's default admin theme where this core has
   * one: Claro left core in Drupal 12.
   */
  protected $defaultTheme = 'claro';

  /**
   * Admin themes in this core, the default one last.
   *
   * @return list<string>
   *   Theme machine names.
   */
  private static function adminThemes(): array {
    $themes = dirname((string) (new \ReflectionClass(WebDriverTestBase::class))->getFileName(), 4) . '/themes/';
    return array_values(array_filter(['claro', 'default_admin'], static fn (string $theme): bool => is_dir($themes . $theme)));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $themes = self::adminThemes();
    $this->defaultTheme = end($themes) ?: 'stark';
    parent::setUp();
    $this->writeSettings([
      'settings' => [
        'environment_guard' => (object) [
          'value' => ['environment' => 'dev', 'type' => 'development', 'force' => TRUE],
          'required' => TRUE,
        ],
      ],
    ]);
    $this->drupalLogin($this->drupalCreateUser([
      'administer environment guard',
      'view environment guard report',
      'access administration pages',
      'view the administration theme',
    ]));
  }

  /**
   * Waits until an element is hidden.
   */
  private function waitHidden(string $selector): void {
    $page = $this->getSession()->getPage();
    $hidden = $page->waitFor(10, static function () use ($page, $selector): bool {
      $element = $page->find('css', $selector);
      return $element !== NULL && !$element->isVisible();
    });
    $this->assertTrue($hidden, "$selector became hidden.");
  }

  /**
   * Dependent fields follow the choices they belong to.
   */
  public function testStates(): void {
    $this->drupalGet('/admin/config/development/environment-guard');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    // The current environment's tab is open.
    $session->waitForElementVisible('css', '[name="policies[development][mail][mode]"]');
    $this->assertFalse($page->find('css', '[name="policies[staging][mail][mode]"]')?->isVisible());

    // Reroute addresses and the prefix appear with "reroute".
    $reroute = '[name="policies[development][mail][reroute_to]"]';
    $this->assertFalse($page->find('css', $reroute)?->isVisible());
    $page->selectFieldOption('policies[development][mail][mode]', 'reroute');
    $this->assertNotNull($session->waitForElementVisible('css', $reroute));
    $this->assertNotNull($session->waitForElementVisible('css', '[name="policies[development][mail][subject_prefix]"]'));
    $page->selectFieldOption('policies[development][mail][mode]', 'allow');
    $this->waitHidden($reroute);
    $this->waitHidden('[name="policies[development][mail][allowed_recipients]"]');

    // Allowed hosts show only for the allowlist; refused hosts hide on "allow".
    $allowed = '[name="policies[development][http][allowed_hosts]"]';
    $denied = '[name="policies[development][http][denied_hosts]"]';
    $this->assertFalse($page->find('css', $allowed)?->isVisible());
    $page->selectFieldOption('policies[development][http][mode]', 'allowlist');
    $this->assertNotNull($session->waitForElementVisible('css', $allowed));
    $page->selectFieldOption('policies[development][http][mode]', 'allow');
    $this->waitHidden($denied);

    // The live-credentials switch belongs to test mode.
    $live = '[name="policies[development][payment][disable_live_credentials]"]';
    $this->assertTrue($page->find('css', $live)?->isVisible());
    $page->selectFieldOption('policies[development][payment][mode]', 'disable');
    $this->waitHidden($live);
  }

  /**
   * Another environment's tab opens from the keyboard and saves.
   */
  public function testKeyboardTabs(): void {
    $this->drupalGet('/admin/config/development/environment-guard');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $session->waitForElementVisible('css', '[name="policies[development][mail][mode]"]');

    $link = $page->find('css', '.vertical-tabs__menu-item a[href="#edit-policies-staging"]');
    $this->assertNotNull($link);
    $link->focus();
    // Enter on the focused tab link, which vertical-tabs.js handles on keydown.
    $link->keyDown(13);
    $this->assertNotNull($session->waitForElementVisible('css', '[name="policies[staging][mail][mode]"]'));

    $page->selectFieldOption('policies[staging][mail][mode]', 'reroute');
    $this->assertNotNull($session->waitForElementVisible('css', '[name="policies[staging][mail][reroute_to]"]'));
    $page->fillField('policies[staging][mail][reroute_to]', 'qa@example.test');
    $page->pressButton('Save configuration');
    $this->assertTrue($session->waitForText('The configuration options have been saved.'));
    $this->assertSame(['qa@example.test'], $this->config('environment_guard.settings')->get('policies.staging.mail.reroute_to'));
  }

  /**
   * Captures the admin screens for a design review, when asked to.
   *
   * Set ENVIRONMENT_GUARD_SCREENSHOTS to a directory to write PNGs there at
   * desktop and phone widths. Without it the test only checks that each
   * screen renders.
   */
  public function testScreens(): void {
    $directory = getenv('ENVIRONMENT_GUARD_SCREENSHOTS');
    $this->drupalLogin($this->drupalCreateUser([
      'administer environment guard',
      'view environment guard report',
      'access administration pages',
      'view the administration theme',
      'administer site configuration',
    ]));
    $screens = [
      'report' => '/admin/reports/environment-guard',
      'settings' => '/admin/config/development/environment-guard',
      'reset' => '/admin/reports/environment-guard/reset-activity',
      'status' => '/admin/reports/status',
    ];
    // Claro and core's newer default admin theme, whichever this core has.
    foreach (self::adminThemes() as $theme) {
      $this->container->get('theme_installer')->install([$theme]);
      $this->config('system.theme')->set('admin', $theme)->save();
      foreach ([[1280, 1024], [390, 844]] as [$width, $height]) {
        $this->getSession()->resizeWindow($width, $height);
        foreach ($screens as $name => $path) {
          $this->drupalGet($path);
          // WebDriver cannot read status codes; an access-denied page would
          // lack the page's own heading.
          $this->assertSession()->pageTextNotContains('You are not authorized');
          // Nothing may overflow the viewport sideways on a phone.
          $overflow = $this->getSession()->evaluateScript('document.documentElement.scrollWidth - document.documentElement.clientWidth');
          if ($width < 500 && $name !== 'status') {
            $wide = $this->getSession()->evaluateScript(<<<'JS'
              (() => {
                const width = document.documentElement.clientWidth;
                return [...document.querySelectorAll('body *')]
                  .filter((element) => element.getBoundingClientRect().right > width + 1)
                  .slice(0, 6)
                  .map((element) => element.tagName.toLowerCase() + '.' + [...element.classList].join('.'))
                  .join(', ');
              })()
              JS);
            $this->assertLessThanOrEqual(1, $overflow, "$name has no horizontal scroll at $width px in $theme; too wide: $wide");
          }
          if (is_string($directory) && $directory !== '') {
            $this->createScreenshot("$directory/$theme-$name-$width.png", FALSE);
          }
        }
      }
    }
  }

}
