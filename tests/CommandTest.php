<?php

declare(strict_types=1);

namespace Pam\Leaf\Tests;

use PHPUnit\Framework\Attributes\RequiresFunction;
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
        foreach (glob($this->project.'/{,.}[!.]*/*', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->project.'/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
        rmdir($this->project);
    }

    #[RequiresFunction('pcntl_exec')]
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

    #[RequiresFunction('pcntl_exec')]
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

    #[RequiresFunction('pcntl_exec')]
    public function testFindsARelativePamBinary(): void
    {
        mkdir($this->project.'/bin');
        copy(__DIR__.'/Fixtures/fake-pam', $this->project.'/bin/pam');
        chmod($this->project.'/bin/pam', 0755);

        [$status, $output] = $this->command(['start'], ['PAM_BINARY' => 'bin/pam']);

        self::assertSame(3, $status);
        self::assertSame('arg=start', $output[0]);
    }

    #[RequiresFunction('pcntl_exec')]
    public function testFindsPamOnThePath(): void
    {
        mkdir($this->project.'/tools');
        copy(__DIR__.'/Fixtures/fake-pam', $this->project.'/tools/pam');
        chmod($this->project.'/tools/pam', 0755);

        [$status, $output] = $this->command(['start'], ['PAM_BINARY' => '', 'PATH' => $this->project.'/tools:'.getenv('PATH')]);

        self::assertSame(3, $status);
        self::assertSame('arg=start', $output[0]);
    }

    public function testRefusesAPamItCannotFind(): void
    {
        [$status, $output, $errors] = $this->command(['start'], ['PAM_BINARY' => 'pam-leaf-missing-pam']);

        self::assertSame(69, $status);
        self::assertSame([''], $output);
        self::assertStringContainsString('cannot find pam-leaf-missing-pam', $errors);
    }

    /**
     * Without pcntl_exec(), PAM would have to run as a child, and a SIGTERM to
     * pam-leaf (a supervisor, `docker stop`) would leave it serving the port.
     */
    public function testRefusesToRunPamAsAChildWithoutPcntl(): void
    {
        [$status, $output, $errors] = $this->command(['start'], [], ['-d', 'disable_functions=pcntl_exec']);

        self::assertSame(69, $status);
        self::assertSame([''], $output);
        self::assertStringContainsString('has no pcntl_exec(), so a SIGTERM would stop pam-leaf and leave PAM serving', $errors);
        self::assertStringContainsString('run `'.__DIR__.'/Fixtures/fake-pam vendor/bin/pam-leaf start`, which uses PAM\'s own PHP, or enable the pcntl extension', $errors);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $variables
     * @param list<string> $phpOptions
     * @return array{int, list<string>, string}
     */
    private function command(array $arguments, array $variables = [], array $phpOptions = []): array
    {
        $environment = getenv();
        unset($environment['LEAF_WORKER'], $environment['PAM_LEAF_ENTRY'], $environment['PAM_LEAF_HOST'], $environment['PAM_LEAF_PORT']);
        $environment['PAM_BINARY'] = __DIR__.'/Fixtures/fake-pam';
        $environment = array_merge($environment, $variables);

        $process = proc_open(
            array_merge([PHP_BINARY], $phpOptions, [dirname(__DIR__).'/bin/pam-leaf'], $arguments),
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
