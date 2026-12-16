# drush-policy-commands

A pre-bootstrap Drush guard that refuses destructive commands against anything
but allowed targets. It is a Symfony `ConsoleCommandEvent` listener, so it runs
before Drush dispatches a command over SSH and before `core:rsync` evaluates
remote paths.

| Command        | Guarded target                                   | Allowed                                                  |
| -------------- | ------------------------------------------------ | -------------------------------------------------------- |
| `sql:drop`     | the site alias                                   | allowlisted aliases (default `@*.local`), or `@self` in DDEV, or `@self` with `DRUSH_POLICY_ALLOW_SELF_DROP=1` ([rollback](#authorizing-a-rollback-self-sqldrop)) |
| `sql:sync`     | the target alias                                 | same                                                     |
| `core:rsync`   | the destination, parsed with Drush's `HostPath`  | same; the alias is checked, never the path string        |
| `site:install` | the site alias                                   | same                                                     |

- Any remote alias (one with a `host`) is refused, whatever its name or path.
- `--db-url`, `--database`, `--target-db-url` and `--target-database` are refused
  (unless empty or `default`): they could select a different database under an
  allowed alias and cannot be verified before bootstrap.
- `@self` is refused outside DDEV. For rollbacks, `DRUSH_POLICY_ALLOW_SELF_DROP=1`
  authorizes `@self` `sql:drop` only (see below).
- A refusal logs an error and exits non-zero (113) without running the command
  or calling SSH.

## Requirements

- Drush 13.7 or newer (enforced through a Composer `conflict`)
- PHP 8.3 or newer
- A project layout like `drupal/recommended-project`: `drupal/core-composer-scaffold`
  (included there) scaffolds the adapter. It is only suggested, not required;
  without it, copy the adapter by hand (see Installation).

## Installation

```sh
composer require helga-agentur/drush-policy-commands:^1.1
```

Drush discovers listeners in the project's `drush/Listeners/` directory, but
not in vendor packages, so the project needs a one-class adapter. Pick one way
to put it there. See Drush's
[Implementing a listener](https://www.drush.org/13.x/listeners/#implementing-a-listener)
for how listeners are written and discovered.

**Automatic, with `drupal/core-composer-scaffold`** (included in Drupal
recommended-project). Allow the package to scaffold in the project's
`composer.json`, then run `composer install` or `composer update`:

```json
"extra": {
    "drupal-scaffold": {
        "allowed-packages": ["helga-agentur/drush-policy-commands"]
    }
}
```

The package maps `stubs/PolicyGuardProxyListener.php` to
`drush/Listeners/PolicyGuardProxyListener.php` and replaces it on every `composer install`/`update`, so it always matches
the package version. Don't edit it; configure the guard in `drush/drush.yml`.

The scaffold plugin also keeps the file out of Git: when the project is a Git
repository and `vendor/` is ignored (as in Drupal recommended-project), it adds
`/PolicyGuardProxyListener.php` to `drush/Listeners/.gitignore`. That small
`.gitignore` is the only thing to commit. A copy that is already tracked stays
tracked, so run `git rm --cached drush/Listeners/PolicyGuardProxyListener.php` if
you adopt the scaffold on a project that committed it by hand. A manual
copy is not ignored; commit it.

**Manual.** Without the scaffold plugin, copy `stubs/PolicyGuardProxyListener.php`
from the package to `drush/Listeners/PolicyGuardProxyListener.php` and commit it.

Drush discovers listeners in the project's `drush/Listeners/` directory, but
not in vendor packages, so the project needs a one-class adapter. The adapter is only:

```php
namespace Drush\Listeners;

use HelgaAgentur\DrushPolicyCommands\Drush\PolicyGuardListener as Guard;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(priority: 100)]
final class PolicyGuardProxyListener extends Guard {}
```

Drush's listener discovery needs the `Listeners` path to be in the project
(`drush/Listeners`), which is why Composer cannot register it directly.
The guard must be installed wherever the command is evaluated: on your machine
for `sql:sync` and `core:rsync`, and on servers too (without DDEV, `@self` is
refused there).

The package replaces the former `Drush\Commands\PolicyCommands` hook class
(deprecated `#[CLI\Hook]`), which is removed. Projects upgrading must add the
adapter.

## Configuring the allowlist

Per project, in `drush/drush.yml` (read before Drupal boots):

```yaml
drush_policy:
  allowed_aliases:
    - '@*.local'
    - '@sandbox.*'
```

Patterns use `fnmatch`. When the key is unset, the default is `@*.local`.

## Authorizing a rollback (`@self` sql:drop)

`sql:drop` against `@self` (no alias) on a server is refused by default.
An operator or script authorizes it for a single command with an environment
variable:

```sh
DRUSH_POLICY_ALLOW_SELF_DROP=1 drush sql:drop -y
```

The value must be exactly `1`; anything else, or unset, keeps the refusal. It
applies to `sql:drop` only; `site:install`, `sql:sync` and `core:rsync` stay
refused. Set it for that command only, and remember it must reach the process
that runs Drush, e.g. on the server:

```sh
ssh deploy@server 'cd /var/www/x && DRUSH_POLICY_ALLOW_SELF_DROP=1 vendor/bin/drush sql:drop -y'
```

## Safe verification

Never test the guard with destructive commands against real remotes. Use
`--simulate`, and a disposable alias on a reserved host plus a stub `ssh` that
records calls and fails:

```sh
mkdir -p /tmp/fakebin && printf '#!/bin/sh\necho "$@" >> /tmp/ssh.log\nexit 255\n' > /tmp/fakebin/ssh && chmod +x /tmp/fakebin/ssh
# drush/sites/x.site.yml: live: { host: live.example.invalid, user: deploy, root: /var/www/x, uri: http://x.live }
PATH=/tmp/fakebin:$PATH drush @x.live site:install -y --simulate; echo "exit $?"
cat /tmp/ssh.log 2>/dev/null   # must not exist or be empty
```

Expect `Refusing to run site:install ...`, a non-zero exit and no SSH calls.
Also try `drush sql:sync @x.local @x.live --simulate` and
`drush rsync @x.local:/a @x.live:/b --simulate`. If a refused command is not
refused, check that `drush/Listeners/PolicyGuardProxyListener.php` exists and run
`drush cache:clear drush`.

## Tests

The integration suite runs the real Drush entry point against a disposable
fixture project with a stub `ssh` (it asserts exit codes and zero SSH calls for
refusals):

```sh
composer install
tests/build-fixture.sh /tmp/policy-fixture
DRUSH_POLICY_FIXTURE=/tmp/policy-fixture composer test
```

Without `DRUSH_POLICY_FIXTURE` the tests are skipped.

## Changelog

### Unreleased (next minor, 1.1.0)

- Replace the `#[CLI\Hook]` class with a pre-bootstrap `ConsoleCommandEvent`
  listener plus a project adapter, scaffolded into `drush/Listeners/`.
- Parse `core:rsync` targets with `HostPath`; check alias and locality.
- Read the allowlist from `drush_policy.allowed_aliases` in `drush/drush.yml`.
- Refuse `--db-url`/`--database` overrides.
- Add `DRUSH_POLICY_ALLOW_SELF_DROP=1` for authorized `@self` `sql:drop`.
- Add the integration test suite.
