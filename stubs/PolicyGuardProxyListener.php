<?php

declare(strict_types=1);

namespace Drush\Listeners;

use HelgaAgentur\DrushPolicyCommands\Drush\PolicyGuardListener as BaseListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

// Without the package the parent class is missing, and declaring the subclass
// would break every Drush command.
if (!class_exists(BaseListener::class)) {
  return;
}

/**
 * Registers the helga-agentur/drush-policy-commands guard in this project.
 *
 * Priority 100 runs the guard before Drush's own `core:rsync` listener, which
 * connects to the remote host to evaluate paths. Override a protected method
 * of the parent class to change the guard for this project.
 */
#[AsEventListener(priority: 100)]
class PolicyGuardProxyListener extends BaseListener {

}
