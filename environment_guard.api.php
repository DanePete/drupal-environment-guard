<?php

/**
 * @file
 * Hooks, events and extension points provided by Environment Guard.
 *
 * Environment Guard invokes no hooks of its own. Other modules extend it
 * through tagged services and an event, documented here.
 */

declare(strict_types=1);

/**
 * @defgroup environment_guard_api Environment Guard extension points
 * @{
 * Events and tagged services for extending Environment Guard.
 *
 * Reacting to enforcement: subscribe to
 * \Drupal\environment_guard\Event\EnvironmentGuardEvents::ENFORCED. The
 * \Drupal\environment_guard\Event\EnforcementEvent carries the category (for
 * example "mail_blocked" or "http_blocked"), the affected item (a mail ID,
 * host, module, queue or route name; never personal data) and the
 * environment.
 * @code
 * final class AlertSubscriber implements EventSubscriberInterface {
 *
 *   public static function getSubscribedEvents(): array {
 *     return [EnvironmentGuardEvents::ENFORCED => 'onEnforced'];
 *   }
 *
 *   public function onEnforced(EnforcementEvent $event): void {
 *     if ($event->category === ActivityRecorder::HTTP_BLOCKED) {
 *       // Tell the team a copy tried to reach a production system.
 *     }
 *   }
 *
 * }
 * @endcode
 *
 * Recognizing another host: implement
 * \Drupal\environment_guard\Environment\Detector\EnvironmentDetectorInterface
 * and tag the service "environment_guard.detector" with a priority. Higher
 * priorities are asked first; the built-in detectors use 70 to 300. Read
 * only the process environment or settings.php, never the database.
 * @code
 * services:
 *   my_host.environment_detector:
 *     class: Drupal\my_host\MyHostDetector
 *     tags:
 *       - { name: environment_guard.detector, priority: 120 }
 * @endcode
 *
 * Adding to the post-clone check: implement
 * \Drupal\environment_guard\Check\CheckInterface and tag the service
 * "environment_guard.check". A check returns
 * \Drupal\environment_guard\Check\Finding objects and changes nothing.
 *
 * Asking about the environment from other code:
 * @code
 * $policy = \Drupal::service('environment_guard.policy_resolver')->getActivePolicy();
 * if ($policy === NULL) {
 *   // Production: nothing is enforced.
 * }
 * @endcode
 *
 * @see \Drupal\environment_guard\Event\EnvironmentGuardEvents
 * @see \Drupal\environment_guard\Environment\EnvironmentResolverInterface
 * @see \Drupal\environment_guard\Policy\PolicyResolverInterface
 * @}
 */
