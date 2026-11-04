<?php

declare(strict_types=1);

namespace HelgaAgentur\DrushPolicyCommands\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandData;
use Consolidation\AnnotatedCommand\Hooks\HookManager;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Drush\Drush;

/**
 * Refuses destructive Drush commands against targets that are not local.
 *
 * Auto-discovered by Drush through its PSR-4 `Drush\Commands` namespace.
 */
final class PolicyCommands extends DrushCommands {

  /**
   * Aliases that guarded commands may target.
   *
   * Entries are fnmatch() patterns. Everything else, including every stage,
   * integration and live alias, is refused. A command without an alias
   * (@self) is only allowed inside DDEV.
   */
  private const ALLOWED_ALIASES = ['@*.local'];

  /**
   * Refuses the command unless the target is allowed.
   *
   * @throws \Exception
   */
  private function assertTargetAllowed(string $alias, string $command): void {
    if ($alias === '@self' || $alias === '') {
      if (getenv('IS_DDEV_PROJECT') === 'true') {
        return;
      }
    }
    else {
      foreach (self::ALLOWED_ALIASES as $pattern) {
        if (fnmatch($pattern, $alias)) {
          return;
        }
      }
    }
    throw new \Exception(dt('Per !file, !command is not allowed against !alias. Allowed: !allowed, or no alias inside DDEV.', [
      '!file' => __FILE__,
      '!command' => $command,
      '!alias' => $alias === '' ? '@self' : $alias,
      '!allowed' => implode(', ', self::ALLOWED_ALIASES),
    ]));
  }

  /**
   * Restricts which targets sql:drop may run against.
   *
   * Drush runs the command on the remote host for remote aliases, where this
   * check is evaluated again with @self, so a server cannot drop itself.
   *
   * @throws \Exception
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'sql:drop')]
  public function sqlDropInit(): void {
    $this->assertTargetAllowed(Drush::aliasManager()->getSelf()->name(), 'sql:drop');
  }

  /**
   * Restricts which targets sql:sync may write to.
   *
   * This package has to be installed on the machine that initiates sql:sync.
   *
   * @throws \Exception
   */
  #[CLI\Hook(type: HookManager::ARGUMENT_VALIDATOR, target: 'sql:sync')]
  public function sqlSyncValidate(CommandData $commandData): void {
    $this->assertTargetAllowed((string) $commandData->input()->getArgument('target'), 'sql:sync');
  }

  /**
   * Restricts which targets core:rsync may write to.
   *
   * @throws \Exception
   */
  #[CLI\Hook(type: HookManager::ARGUMENT_VALIDATOR, target: 'core:rsync')]
  public function rsyncValidate(CommandData $commandData): void {
    $this->assertTargetAllowed((string) $commandData->input()->getArgument('target'), 'core:rsync');
  }

  /**
   * Restricts site:install to the local DDEV project or local aliases.
   *
   * @throws \Exception
   */
  #[CLI\Hook(type: HookManager::ARGUMENT_VALIDATOR, target: 'site:install')]
  public function siteInstallValidate(): void {
    $this->assertTargetAllowed(Drush::aliasManager()->getSelf()->name(), 'site:install');
  }

}
