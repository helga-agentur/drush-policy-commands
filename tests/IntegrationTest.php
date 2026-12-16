<?php

namespace HelgaAgentur\DrushPolicyCommands\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the installed Drush entry point against a disposable fixture project.
 *
 * Build the fixture with tests/build-fixture.sh and point DRUSH_POLICY_FIXTURE
 * at it. A stub ssh on PATH records every call, so "blocked before dispatch"
 * means an empty ssh log.
 */
class IntegrationTest extends TestCase {

  private string $fixture;

  protected function setUp(): void {
    $fixture = getenv('DRUSH_POLICY_FIXTURE');
    if (!$fixture || !is_file($fixture . '/vendor/bin/drush')) {
      $this->markTestSkipped('Set DRUSH_POLICY_FIXTURE to a project built by tests/build-fixture.sh.');
    }
    $this->fixture = $fixture;
    @unlink($fixture . '/ssh.log');
  }

  /**
   * @return array{0:int,1:string}
   */
  private function drush(array $args, array $env = []): array {
    $cmd = escapeshellarg($this->fixture . '/vendor/bin/drush') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' --simulate 2>&1';
    $environment = $env + [
      'PATH' => $this->fixture . '/fakebin:' . getenv('PATH'),
      'IS_DDEV_PROJECT' => 'false',
    ];
    $prefix = '';
    foreach ($environment as $k => $v) {
      $prefix .= $k . '=' . escapeshellarg($v) . ' ';
    }
    exec('cd ' . escapeshellarg($this->fixture) . ' && env ' . $prefix . $cmd, $out, $code);
    return [$code, implode("\n", $out)];
  }

  private function sshCalls(): int {
    $log = $this->fixture . '/ssh.log';
    return is_file($log) ? count(file($log)) : 0;
  }

  public static function refusals(): array {
    return [
      'site:install on remote' => [['@x.live', 'site:install', '-y']],
      'sql:drop on remote' => [['@x.live', 'sql:drop', '-y']],
      'sql:sync to remote' => [['sql:sync', '@x.local', '@x.live', '-y']],
      'rsync to remote' => [['rsync', '@x.local:%files', '@x.live:%files', '-y']],
      'rsync to remote path ending in .local' => [['rsync', '@x.local:/tmp/a', '@x.live:/tmp/b.local', '-y']],
      'direct @self sql:drop' => [['sql:drop', '-y']],
      'direct @self site:install' => [['site:install', '-y']],
      '--db-url override' => [['@x.local', 'sql:drop', '-y', '--db-url=sqlite://other.sqlite']],
      '--database override' => [['@x.local', 'sql:drop', '-y', '--database=other']],
    ];
  }

  #[DataProvider('refusals')]
  public function testRefusalExitsNonZeroWithoutSsh(array $args): void {
    [$code, $output] = $this->drush($args);
    $this->assertNotSame(0, $code, $output);
    $this->assertStringContainsString('Refusing to run', $output);
    $this->assertSame(0, $this->sshCalls(), 'ssh must not be called for a refused command.');
  }

  public function testLocalRsyncWithAliasPathTargetIsAllowed(): void {
    [$code, $output] = $this->drush(['rsync', '@x.local:/tmp/a', '@x.local:/tmp/policy-b', '-y']);
    $this->assertStringNotContainsString('Refusing to run', $output);
    $this->assertSame(0, $code, $output);
  }

  public function testSelfDropIsAuthorizedByEnvironmentVariable(): void {
    [$code, $output] = $this->drush(['sql:drop', '-y'], ['DRUSH_POLICY_ALLOW_SELF_DROP' => '1']);
    $this->assertStringNotContainsString('Refusing to run', $output);
  }

  public function testEnvironmentVariableDoesNotUnlockOtherCommands(): void {
    foreach ([['site:install', '-y'], ['sql:sync', '@x.local', '@self', '-y']] as $args) {
      [$code, $output] = $this->drush($args, ['DRUSH_POLICY_ALLOW_SELF_DROP' => '1']);
      $this->assertNotSame(0, $code, $output);
      $this->assertStringContainsString('Refusing to run', $output);
    }
  }

  public function testAllowlistIsReadFromDrushYml(): void {
    $file = $this->fixture . '/drush/drush.yml';
    $original = file_get_contents($file);
    file_put_contents($file, $original . "drush_policy:\n  allowed_aliases:\n    - '@x.staging'\n");
    try {
      [$code, $output] = $this->drush(['@x.local', 'sql:drop', '-y']);
      $this->assertNotSame(0, $code, $output);
      $this->assertStringContainsString('Refusing to run', $output);
    }
    finally {
      file_put_contents($file, $original);
    }
  }

}
