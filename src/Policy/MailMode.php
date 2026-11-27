<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * What happens to mail addressed to anyone outside the allowed recipients.
 */
enum MailMode: string {

  // Mail is sent as addressed.
  case Allow = 'allow';
  // Mail goes to the reroute addresses instead.
  case Reroute = 'reroute';
  // Mail is not sent.
  case Block = 'block';

}
