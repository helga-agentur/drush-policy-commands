#!/usr/bin/env bash
# Builds a disposable Drush project (real Drush + Drupal core, SQLite settings,
# a stub ssh that logs every call) with this package and its adapter installed.
# Usage: tests/build-fixture.sh <target-dir>
set -euo pipefail

PACKAGE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TARGET="${1:?Usage: build-fixture.sh <target-dir>}"
COMPOSER="${COMPOSER_BIN:-composer}"

mkdir -p "$TARGET"
TARGET="$(cd "$TARGET" && pwd)"
cd "$TARGET"

cat > composer.json <<JSON
{
  "name": "fixture/project",
  "version": "1.0.0",
  "require": {
    "drush/drush": "^13.7",
    "drupal/core": "^11",
    "composer/installers": "^2",
    "helga-agentur/drush-policy-commands": "*@dev"
  },
  "repositories": [{"type": "path", "url": "$PACKAGE_DIR", "options": {"symlink": false}}],
  "extra": {"installer-paths": {"docroot/core": ["type:drupal-core"]}},
  "config": {"allow-plugins": {"composer/installers": true, "drupal/core-composer-scaffold": false, "symfony/runtime": false}}
}
JSON

"$COMPOSER" install -n --no-progress ${COMPOSER_ARGS:-}

# Drush resolves the root via the installed drupal/core package: keep it in docroot/core.
if [ -d vendor/drupal/core ] && [ ! -L vendor/drupal/core ] && [ ! -d docroot/core ]; then
  mkdir -p docroot
  mv vendor/drupal/core docroot/core
  ln -s ../../docroot/core vendor/drupal/core
fi

mkdir -p docroot/sites/default drush/sites fakebin
echo '<?php return require __DIR__ . "/../vendor/autoload.php";' > docroot/autoload.php
cat > docroot/sites/default/settings.php <<PHP
<?php
\$databases['default']['default'] = ['driver' => 'sqlite', 'database' => '$TARGET/db.sqlite'];
\$settings['hash_salt'] = 'fixture';
PHP
cat > drush/drush.yml <<YML
options:
  root: $TARGET/docroot
  uri: http://default
YML
cat > drush/sites/x.site.yml <<YML
local:
  root: $TARGET/docroot
  uri: http://x.local
live:
  host: live.example.invalid
  user: deploy
  root: /var/www/x
  uri: http://x.live
YML
cat > fakebin/ssh <<SH
#!/bin/sh
echo "\$@" >> "$TARGET/ssh.log"
exit 255
SH
chmod +x fakebin/ssh

mkdir -p drush/Listeners
cp "$PACKAGE_DIR/stubs/PolicyGuardProxyListener.php" drush/Listeners/PolicyGuardProxyListener.php
