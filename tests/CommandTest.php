<?php

declare(strict_types=1);

namespace Pam\Leaf\Tests;

use PHPUnit\Framework\TestCase;

/**
 * bin/pam-leaf with tests/Fixtures/fake-pam standing in for PAM.
 */
final class CommandTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir().'/pam-leaf-command-'.bin2hex(random_bytes(6));
        mkdir($this->project);
        file_put_contents($this->project.'/index.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->project.'/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->project);
    }

    public function testStartsPamWithLeafsWorkerModeAndTheDefaults(): void
    {
        [$status, $output] = $this->command(['start']);

        // PAM's exit status is the command's
        self::assertSame(3, $status);
        self::assertSame([
            'arg=start',
            'arg='.dirname(__DIR__).'/bin/pam-leaf-worker.php',
            'LEAF_WORKER=1',
            'PAM_LEAF_ENTRY='.realpath($this->project).'/index.php',
            'PAM_LEAF_HOST=127.0.0.1',
            'PAM_LEAF_PORT=8000',
            'cwd='.realpath($this->project),
        ], $output);
    }

    public function testOptionsInBothSpellingsAndPamOptionsPassThrough(): void
    {
        file_put_contents($this->project.'/server.php', "<?php\n");

        [, $output] = $this->command([
            'start', '--workers=4', '--host', '0.0.0.0', '--port=9000', '--entry', 'server.php',
            '--max-requests', '500', '--isolate-php-extensions', '--php-extension=mbstring',
        ]);

        self::assertSame([
            'arg=start',
            'arg='.dirname(__DIR__).'/bin/pam-leaf-worker.php',
            'arg=--workers',
            'arg=4',
            'arg=--max-requests',
            'arg=500',
            'arg=--isolate-php-extensions',
            'arg=--php-extension=mbstring',
            'LEAF_WORKER=1',
            'PAM_LEAF_ENTRY='.realpath($this->project).'/server.php',
            'PAM_LEAF_HOST=0.0.0.0',
            'PAM_LEAF_PORT=9000',
            'cwd='.realpath($this->project),
        ], $output);
    }

    public function testRefusesAProjectWithoutTheEntryScript(): void
    {
        unlink($this->project.'/index.php');

        [$status, , $errors] = $this->command(['start']);

        self::assertSame(66, $status);
        self::assertStringContainsString('index.php not found', $errors);
    }

    public function testRefusesAnInvalidPort(): void
    {
        [$status, , $errors] = $this->command(['start', '--port', '70000']);

        self::assertSame(64, $status);
        self::assertStringContainsString('--port must be between 1 and 65535', $errors);
    }

    public function testRefusesAnUnknownMode(): void
    {
        [$status, , $errors] = $this->command(['serve']);

        self::assertSame(64, $status);
        self::assertStringContainsString('expected start', $errors);
    }

    public function testHelp(): void
    {
        [$status, $output] = $this->command(['start', '--help']);

        self::assertSame(0, $status);
        self::assertStringStartsWith('Usage: vendor/bin/pam-leaf start', $output[0]);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, list<string>, string}
     */
    private function command(array $arguments): array
    {
        $environment = getenv();
        unset($environment['LEAF_WORKER'], $environment['PAM_LEAF_ENTRY'], $environment['PAM_LEAF_HOST'], $environment['PAM_LEAF_PORT']);
        $environment['PAM_BINARY'] = __DIR__.'/Fixtures/fake-pam';

        $process = proc_open(
            array_merge([PHP_BINARY, dirname(__DIR__).'/bin/pam-leaf'], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->project,
            $environment,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), explode("\n", rtrim($output, "\n")), $errors];
    }
}
