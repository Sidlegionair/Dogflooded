<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class BoundariesTest extends TestCase
{
    private string $root;
    private string|false $cache;
    private Index $index;
    private Boundaries $boundaries;

    private const YAML = <<<'YAML'
deptrac:
  paths: [Payroll, HR]
  layers:
    - name: Payroll
      collectors:
        - type: directory
          value: '^Payroll/.*'
    - name: HR
      collectors:
        - type: directory
          value: 'HR/.*'
  ruleset:
    Payroll: []
    HR: [Payroll]
YAML;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/boundaries-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/Payroll', 0700, true);
        mkdir($this->root . '/HR', 0700);
        $this->cache = getenv('XDG_CACHE_HOME');
        putenv('XDG_CACHE_HOME=' . $this->root . '-cache');
        $repo = new Repository($this->root);
        $this->boundaries = new Boundaries($repo);
        $this->index = new Index($repo, 0);
    }

    protected function tearDown(): void
    {
        unset($this->index);
        putenv($this->cache === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $this->cache);
        foreach (glob($this->root . '-cache/dogflooded-php/*', GLOB_ONLYDIR) ?: [] as $dir) {
            foreach (glob($dir . '/index.sqlite*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        rmdir($this->root . '-cache/dogflooded-php');
        rmdir($this->root . '-cache');
        foreach (['/Payroll','/HR',''] as $dir) {
            foreach (glob($this->root . $dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->root . $dir);
        }
    }

    public function testComposerReadsOnlyDeclarativeMappingFields(): void
    {
        file_put_contents($this->root . '/composer.json', json_encode([
            'scripts' => ['install' => 'DO_NOT_EXECUTE'],
            'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/Payroll/composer.json', json_encode([
            'autoload' => ['psr-4' => ['Org\\Pay\\' => ['src/', './lib', '/etc', '../../outside']]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/HR/composer.json', '{');
        self::assertSame(['psr4' => [
            ['namespace' => 'Tests\\', 'path' => 'tests/', 'dev' => true],
            ['namespace' => 'Org\\Pay\\', 'path' => 'Payroll/src/', 'dev' => false],
            ['namespace' => 'Org\\Pay\\', 'path' => 'Payroll/lib/', 'dev' => false],
        ]], $this->boundaries->overview($this->index));
    }

    public function testOnlyForbiddenDependenciesBecomeCandidates(): void
    {
        file_put_contents($this->root . '/deptrac.yml', self::YAML);
        file_put_contents($this->root . '/Payroll/A.php', '<?php class A extends B {} class Pay {}');
        file_put_contents($this->root . '/HR/B.php', '<?php class B extends Pay {}');
        $this->index->refresh();
        $result = $this->boundaries->overview($this->index)['deptrac'];
        self::assertIsArray($result);
        self::assertSame('subset', $result['status']);
        self::assertIsArray($result['candidates']);
        self::assertCount(1, $result['candidates']);
        self::assertIsArray($result['candidates'][0]);
        self::assertSame('Payroll', $result['candidates'][0]['from']);
        self::assertSame('HR', $result['candidates'][0]['to']);
        self::assertSame('exact', $result['candidates'][0]['confidence']);
        self::assertFalse($result['truncated']);
    }

    public function testUnknownRulesCannotSilentlyChangeMeaning(): void
    {
        $inputs = [
            str_replace('^Payroll/.*', '^(x+)+$/.*', self::YAML),
            str_replace('Payroll: []', 'Payroll: [+HR]', self::YAML),
            "imports: [unsafe.yml]\n" . self::YAML,
            "deptrac: !php/const PHP_VERSION",
            "deptrac: {layers: &l [], ruleset: *l}",
            "deptrac: [",
        ];
        foreach ($inputs as $unsafe) {
            file_put_contents($this->root . '/deptrac.yaml', $unsafe);
            self::assertSame(
                ['status' => 'unsupported_or_invalid'],
                $this->boundaries->overview($this->index)['deptrac']
            );
        }
    }
}
