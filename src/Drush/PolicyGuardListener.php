<?php

declare(strict_types=1);

namespace HelgaAgentur\DrushPolicyCommands\Drush;

use Consolidation\SiteAlias\HostPath;
use Consolidation\SiteAlias\SiteAlias;
use Drush\Drush;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Refuses destructive Drush commands against targets that are not allowed.
 *
 * Runs as a `ConsoleCommandEvent` listener, before Drush bootstraps Drupal,
 * dispatches the command over SSH, or evaluates remote rsync paths.
 *
 * Drush discovers listeners only in the project's `drush/Listeners`
 * directory and does not inherit `#[AsEventListener]`, so a project registers
 * this class through the adapter in `stubs/PolicyGuardListener.php`.
 *
 * Allowed aliases come from `drush_policy.allowed_aliases` in the project's
 * `drush/drush.yml` (fnmatch patterns, default `@*.local`).
 */
class PolicyGuardListener {

  /**
   * Drush configuration key holding the allowed alias patterns.
   */
  const CONFIG_KEY = 'drush_policy.allowed_aliases';

  /**
   * Alias patterns that are allowed when the configuration key is unset.
   */
  const DEFAULT_ALLOWED_ALIASES = ['@*.local'];

  /**
   * Environment variable that authorizes `@self` sql:drop when set to 1.
   */
  const ALLOW_SELF_DROP_VARIABLE = 'DRUSH_POLICY_ALLOW_SELF_DROP';

  /**
   * Options that can select another database than the one of the alias.
   */
  const DATABASE_OVERRIDE_OPTIONS = ['db-url', 'database', 'target-db-url', 'target-database'];

  /**
   * Disables a guarded command that targets something that is not allowed.
   */
  public function __invoke(ConsoleCommandEvent $event): void {
    $command = $event->getCommand()?->getName();
    if ($command === NULL || !in_array($command, ['sql:drop', 'sql:sync', 'core:rsync', 'site:install'], TRUE)) {
      return;
    }

    try {
      $reason = $this->check($command, $event->getInput());
    }
    catch (\Throwable $e) {
      $reason = sprintf('the target could not be verified (%s)', $e->getMessage());
    }
    if ($reason === NULL) {
      return;
    }

    Drush::logger()->error(sprintf('Refusing to run %s: %s. Allowed aliases: %s, or no alias inside DDEV.', $command, $reason, implode(', ', $this->allowedAliases())));
    $event->disableCommand();
    $event->stopPropagation();
  }

  /**
   * Returns why the command is refused, or NULL if it may run.
   */
  protected function check(string $command, InputInterface $input): ?string {
    $override = $this->databaseOverride($command, $input);
    if ($override !== NULL) {
      return sprintf('--%s selects a database that cannot be verified', $override);
    }

    $aliasManager = Drush::aliasManager();
    $allowSelfDrop = $command === 'sql:drop' && getenv(self::ALLOW_SELF_DROP_VARIABLE) === '1';

    switch ($command) {
      case 'sql:drop':
      case 'site:install':
        return $this->checkRecord($aliasManager->getSelf(), $allowSelfDrop);

      case 'sql:sync':
        $target = (string) $input->getArgument('target');
        $record = $aliasManager->get($target);
        if ($record === FALSE) {
          return sprintf('the target %s is not a site alias', $target);
        }
        return $this->checkRecord($record, FALSE);

      case 'core:rsync':
        // Never match the raw string: the alias, its locality and the path
        // are parsed apart, and the path is not evaluated here.
        $target = (string) $input->getArgument('target');
        return $this->checkRecord(HostPath::create($aliasManager, $target)->getSiteAlias(), FALSE);
    }
    return NULL;
  }

  /**
   * Checks the resolved alias record.
   */
  protected function checkRecord(SiteAlias $record, bool $allowSelf): ?string {
    $name = $record->name();
    if ($record->isRemote()) {
      return sprintf('%s is a remote target', $name === '' ? 'the target' : $name);
    }

    if (in_array($name, ['', '@self', '@none'], TRUE)) {
      if (getenv('IS_DDEV_PROJECT') === 'true') {
        return NULL;
      }
      return $allowSelf ? NULL : sprintf('@self is only allowed inside DDEV (or with %s=1 for sql:drop)', self::ALLOW_SELF_DROP_VARIABLE);
    }

    foreach ($this->allowedAliases() as $pattern) {
      if (fnmatch($pattern, $name)) {
        return NULL;
      }
    }
    return sprintf('%s is not an allowed alias', $name);
  }

  /**
   * Returns the first database override option in use, if any.
   *
   * Looks at the command line and at Drush configuration, which is injected
   * into the command only after this event.
   */
  protected function databaseOverride(string $command, InputInterface $input): ?string {
    $config = Drush::config();
    $commandKey = 'command.' . str_replace(':', '.', $command) . '.options.';
    foreach (self::DATABASE_OVERRIDE_OPTIONS as $option) {
      $values = [$config->get('options.' . $option), $config->get($commandKey . $option)];
      if ($input->hasOption($option)) {
        $values[] = $input->getOption($option);
      }
      foreach ($values as $value) {
        if ($value !== NULL && $value !== FALSE && $value !== '' && $value !== 'default') {
          return $option;
        }
      }
    }
    return NULL;
  }

  /**
   * Returns the allowed alias patterns.
   *
   * @return string[]
   *   The fnmatch patterns.
   */
  protected function allowedAliases(): array {
    $configured = Drush::config()->get(self::CONFIG_KEY);
    if ($configured === NULL) {
      return self::DEFAULT_ALLOWED_ALIASES;
    }
    return array_values(array_filter((array) $configured, is_string(...)));
  }

}
