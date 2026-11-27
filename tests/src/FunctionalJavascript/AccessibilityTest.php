<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\FunctionalJavascript;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs axe-core's WCAG 2.2 A and AA rules, and checks narrow screens.
 *
 * The axe-core library ships with core's JavaScript development
 * dependencies (core/node_modules). Where those are not installed the axe
 * checks are skipped with a message; the narrow-screen checks still run.
 */
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class AccessibilityTest extends DeliveryPromiseWebDriverTestBase {

  /**
   * Every screen and storefront output, in a plain and a full theme.
   */
  public function testScreens(): void {
    $this->createPolicy();
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $product_path = (string) $product?->toUrl()->toString();
    $this->createVariation('NW-LAMP', [$this->store]);

    $axe = DRUPAL_ROOT . '/core/node_modules/axe-core/axe.min.js';
    $source = is_file($axe) ? (string) file_get_contents($axe) : NULL;
    $found = [];

    // The storefront, in core's minimal theme and in a full one.
    $themes = ['stark'];
    $full = $this->fullTheme();
    if ($full !== NULL) {
      $this->container->get('theme_installer')->install([$full]);
      $themes[] = $full;
    }
    foreach ($themes as $theme) {
      $this->config('system.theme')->set('default', $theme)->save();
      $this->drupalGet($product_path);
      $this->setBrowserClock('2026-11-30 10:00');
      $this->waitForText('[data-delivery-promise-ship]', 'Order within 4 hours to ship today.');
      $found = array_merge($found, $this->check($source, "$theme product"));
      $this->assertNoSidewaysScroll("$theme product");
    }
    $this->config('system.theme')->set('default', 'stark')->save();

    // The cart, with a line that ships from another warehouse.
    $this->drupalGet($product_path);
    $this->getSession()->getPage()->pressButton('Add to cart');
    $this->assertTrue($this->assertSession()->waitForText('added to'));
    $this->drupalGet('cart');
    $this->assertSession()->elementExists('css', '.delivery-promise-summary');
    $found = array_merge($found, $this->check($source, 'cart'));

    // The admin screens: in Stark, core's unstyled theme, whose browser-default
    // radios and disclosure triangles are smaller than 24 pixels whatever
    // module renders them, so target size is checked in the full theme.
    $this->drupalLogin($this->drupalCreateUser(['administer commerce delivery promise', 'access administration pages']));
    foreach ($themes as $theme) {
      $this->config('system.theme')->set('default', $theme)->save();
      $skip = $theme === 'stark' ? ['target-size'] : [];
      foreach ([
        'admin/commerce/config/store/delivery-promises',
        'admin/commerce/config/store/delivery-promises/add',
        'admin/commerce/config/store/delivery-promises/acme',
        'admin/commerce/config/store/delivery-promises/acme/delete',
      ] as $path) {
        $this->drupalGet($path);
        $found = array_merge($found, $this->check($source, "$theme $path", $skip));
        $this->assertNoSidewaysScroll("$theme $path");
      }
      // The edit form with a preview showing.
      $this->drupalGet('admin/commerce/config/store/delivery-promises/acme');
      $this->getSession()->getPage()->pressButton('Update preview');
      $this->assertNotNull($this->assertSession()->waitForElement('css', '.delivery-promise-preview__table'));
      $found = array_merge($found, $this->check($source, "$theme preview", $skip));
      $this->assertNoSidewaysScroll("$theme preview");
    }

    $this->assertSame([], $found);

    if ($source !== NULL) {
      // The harness itself works: an image without alternative text fails.
      $this->getSession()->executeScript("(document.querySelector('main') || document.body).insertAdjacentHTML('beforeend', '<img src=\"logo.png\">');");
      $this->assertStringContainsString('image-alt', implode("\n", $this->check($source, 'self-check')));
    }
    else {
      $this->markTestSkipped('axe-core is not installed in core/node_modules; only the narrow-screen checks ran.');
    }
  }

  /**
   * Returns a styled core theme to test in besides Stark, if there is one.
   *
   * Olivero on Drupal 11. Drupal 12 core has no styled front-end theme, but
   * its default_admin theme styles every element the module outputs.
   */
  private function fullTheme(): ?string {
    $themes = $this->container->get('extension.list.theme');
    foreach (['olivero', 'default_admin', 'claro'] as $theme) {
      if ($themes->exists($theme)) {
        return $theme;
      }
    }
    return NULL;
  }

  /**
   * Saves a screenshot when the run keeps browser output.
   */
  private function screenshot(string $label, string $width): void {
    $directory = getenv('BROWSERTEST_OUTPUT_DIRECTORY');
    if (is_string($directory) && $directory !== '' && is_dir($directory)) {
      $this->createScreenshot($directory . '/cdp-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($label)) . '-' . $width . '.png', FALSE);
    }
  }

  /**
   * Runs axe on the page and returns its violations.
   *
   * @param string|null $source
   *   The axe-core script, or NULL when it is not installed.
   * @param string $label
   *   What the page is, for the report.
   * @param list<string> $skip
   *   Rules not to run.
   *
   * @return list<string>
   *   One line per violated rule, with the offending elements.
   */
  private function check(?string $source, string $label, array $skip = []): array {
    if ($source === NULL) {
      return [];
    }
    $this->getSession()->executeScript($source);
    $rules = json_encode(array_fill_keys($skip, ['enabled' => FALSE]) ?: new \stdClass());
    $this->getSession()->executeScript("window.cdpAxeRules = $rules;");
    $this->getSession()->executeScript(<<<'JS'
      window.cdpAxe = null;
      // The module's output is in the main content; the theme's chrome is
      // the theme's to test.
      axe.run(document.querySelector('main') || document, {
        runOnly: {type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']},
        rules: window.cdpAxeRules
      }).then(function (results) {
        window.cdpAxe = results.violations.map(function (v) {
          return v.id + ': ' + v.nodes.map(function (n) { return n.target.join(' '); }).join(', ');
        });
      });
      JS);
    $this->assertTrue($this->getSession()->wait(20000, 'window.cdpAxe !== null'), 'axe finished.');
    $violations = (array) $this->getSession()->evaluateScript('window.cdpAxe');
    return array_values(array_map(static fn ($violation): string => "$label: $violation", $violations));
  }

  /**
   * Checks that a 375 pixel wide screen needs no sideways scrolling.
   *
   * With a browser output directory, screenshots at both widths are saved
   * there for the design review.
   */
  private function assertNoSidewaysScroll(string $label): void {
    $this->screenshot($label, 'wide');
    $this->getSession()->resizeWindow(375, 812);
    $overflow = $this->getSession()->evaluateScript('document.documentElement.scrollWidth - document.documentElement.clientWidth');
    $this->screenshot($label, 'narrow');
    $this->getSession()->resizeWindow(1280, 1024);
    $this->assertLessThanOrEqual(0, $overflow, "$label scrolls sideways on a narrow screen.");
  }

}
