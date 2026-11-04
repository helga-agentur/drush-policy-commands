# drush-policy-commands

Drush safeguards that refuse destructive commands against anything but local
targets.

| Command        | Allowed                                                      |
| -------------- | ------------------------------------------------------------ |
| `sql:drop`     | `@*.local` aliases, or no alias (`@self`) inside DDEV        |
| `sql:sync`     | target is a `@*.local` alias, or `@self` inside DDEV         |
| `core:rsync`   | target is a `@*.local` alias, or `@self` inside DDEV         |
| `site:install` | `@*.local` aliases, or no alias (`@self`) inside DDEV        |

Everything else, including every stage, integration and live alias, is refused.
The check also runs on the servers (without DDEV, `@self` is refused), so a
server cannot drop or reinstall itself either.

## Requirements

- Drush 13.7 or newer (enforced through a Composer `conflict`)
- PHP 8.3 or newer

## Installation

```sh
composer require helga-agentur/drush-policy-commands
```

The package is auto-discovered by Drush through its PSR-4 `Drush\Commands`
namespace; no further configuration is needed. It must be installed on the
machine that runs the command (for `sql:sync` and `core:rsync`, the machine that
initiates it).

## Changing the allowed aliases

The allowlist is the `ALLOWED_ALIASES` constant (fnmatch patterns) in
`src/Drush/Commands/PolicyCommands.php`.
