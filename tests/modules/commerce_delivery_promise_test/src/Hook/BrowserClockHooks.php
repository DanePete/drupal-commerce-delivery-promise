<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise_test\Hook;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Gives the countdown a browser clock that does not depend on the real date.
 */
final class BrowserClockHooks {

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   Finds this module's path.
   */
  public function __construct(
    #[Autowire(service: 'extension.list.module')]
    protected ModuleExtensionList $moduleList,
  ) {}

  /**
   * Implements hook_library_info_alter().
   *
   * Runs js/browser-clock.js right after the countdown script defines its
   * clock and before it reads it.
   *
   * @param array<string, array<string, mixed>> $libraries
   *   The libraries of the extension.
   * @param string $extension
   *   The extension.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension !== 'commerce_delivery_promise' || !isset($libraries['countdown']['js']) || !is_array($libraries['countdown']['js'])) {
      return;
    }
    $libraries['countdown']['js']['/' . $this->moduleList->getPath('commerce_delivery_promise_test') . '/js/browser-clock.js'] = [];
  }

}
