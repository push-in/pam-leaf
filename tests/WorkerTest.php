<?php

declare(strict_types=1);

namespace Pam\Leaf\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Serves requests with Pam\Leaf\Worker inside PAM's embedded PHP, where Leaf
 * runs as it does on a PAM worker (PHP_SAPI is not "cli"). Each case is a
 * fresh process: LEAF_WORKER is a constant Leaf defines once.
 *
 * @phpstan-type Response array{status: int, headers: list<string>, body: string, levelKept: bool, error: ?string}
 * @phpstan-type Report array{reason: ?string, sapi: string, bootLeftover?: string, bootError?: string, responses?: list<Response>, deferred?: list<string>, boots?: int, stdout: string, stderr: string}
 */
final class WorkerTest extends TestCase
{
    public function testStateOfOneVisitorDoesNotReachTheNext(): void
    {
        $report = $this->serve([['GET', '/login/ada'], ['GET', '/me'], ['GET', '/?q=1'], ['GET', '/']]);

        self::assertNull($report['reason']);
        // `pam` in pam start workers after PAM 2.2.44, `embed` before
        self::assertContains($report['sapi'], ['embed', 'pam']);
        self::assertSame(['me' => 'ada'], $this->json($report, 0));
        // the reset Leaf modules register runs before every request
        self::assertSame(['me' => null], $this->json($report, 1));
        // the app is booted once; the query belongs to its request only
        self::assertSame(['boots' => 1, 'query' => '1'], $this->json($report, 2));
        self::assertSame(['boots' => 1, 'query' => null], $this->json($report, 3));
        self::assertSame(1, $report['boots'] ?? null);
    }

    public function testBootOutputIsDiscarded(): void
    {
        $report = $this->serve([['GET', '/me']]);

        self::assertSame('', $report['bootLeftover'] ?? null);
        self::assertSame('{"me":null}', $this->response($report, 0)['body']);
    }

    public function testTheBodyStaysInPamsBufferAndItsLevelIsKept(): void
    {
        // Leaf's Response::send() closes every output buffer outside the CLI
        $report = $this->serve([['GET', '/me'], ['GET', '/me']]);

        foreach ([$this->response($report, 0), $this->response($report, 1)] as $response) {
            self::assertTrue($response['levelKept']);
            self::assertSame('{"me":null}', $response['body']);
            self::assertNull($response['error']);
        }
        self::assertSame('', $report['stdout']);
    }

    /**
     * Leaf works the session cookie's Secure flag out from the request, and
     * a worker builds the app before any request: each request has to get
     * its own (leaf-worker-runtimes.patch).
     */
    public function testTheSessionCookieIsSecureOnlyOverHttps(): void
    {
        $report = $this->serve([
            ['GET', '/session'],
            ['GET', '/session', ['HTTPS' => 'on']],
            ['GET', '/session', ['HTTPS' => 'off']],
        ]);

        foreach ([false, true, false] as $index => $secure) {
            self::assertSame(['secure' => $secure], $this->json($report, $index));
            $cookies = array_values(array_filter(
                $this->response($report, $index)['headers'],
                static fn (string $header): bool => stripos($header, 'set-cookie: '.session_name().'=') === 0,
            ));
            self::assertCount(1, $cookies, 'request '.$index);
            self::assertSame($secure, stripos($cookies[0], '; secure') !== false, $cookies[0]);
        }
    }

    /**
     * A route that waits on a PAM async API loses pam-leaf's buffer while the
     * request is suspended (README, "Known limitations"), and Leaf's send() then
     * writes the body past PAM's buffers. That must be a 500 that says why,
     * never an empty 200.
     */
    public function testAResponseWrittenPastPamsBuffersIsAnswered500(): void
    {
        $report = $this->serve([['GET', '/suspend'], ['GET', '/me']]);

        $lost = $this->response($report, 0);
        self::assertSame(500, $lost['status']);
        self::assertStringContainsString('the response was lost', $lost['body']);
        self::assertSame(['Content-Type: text/plain; charset=UTF-8'], $this->contentTypes($report, 0));
        self::assertTrue($lost['levelKept']);
        self::assertNull($lost['error']);
        self::assertSame('{"waited":true}', $report['stdout']);
        self::assertStringContainsString('pam-leaf: the response of GET /suspend was written past', $report['stderr']);

        // the worker goes on
        self::assertSame('{"me":null}', $this->response($report, 1)['body']);
    }

    public function testExitEndsTheRequestAndNotTheWorker(): void
    {
        $report = $this->serve([['GET', '/exit'], ['GET', '/me']]);

        self::assertSame(409, $this->response($report, 0)['status']);
        self::assertSame('stopped here', $this->response($report, 0)['body']);
        self::assertSame(['me' => null], $this->json($report, 1));
    }

    public function testRedirect(): void
    {
        $report = $this->serve([['GET', '/redirect']]);

        self::assertSame(302, $this->response($report, 0)['status']);
        self::assertContains('Location: /elsewhere', $this->response($report, 0)['headers']);
    }

    public function testAnExceptionGetsLeafsErrorPageAndTheWorkerGoesOn(): void
    {
        $report = $this->serve([['GET', '/boom'], ['GET', '/me']]);

        self::assertSame(500, $this->response($report, 0)['status']);
        self::assertNull($this->response($report, 0)['error']);
        self::assertStringContainsString('<!doctype html>', $this->response($report, 0)['body']);
        self::assertContains('Content-Type: text/html; charset=UTF-8', $this->response($report, 0)['headers']);
        self::assertSame(['me' => null], $this->json($report, 1));
    }

    public function testNotFoundPage(): void
    {
        $report = $this->serve([['GET', '/nope']]);

        self::assertSame(404, $this->response($report, 0)['status']);
        self::assertStringContainsString('<!doctype html>', $this->response($report, 0)['body']);
    }

    /**
     * PHP labels a body without a Content-Type with default_mimetype and
     * default_charset; Leaf's pages rely on it.
     */
    public function testEchoedBodyGetsPhpsDefaultContentType(): void
    {
        $report = $this->serve([['GET', '/echo']]);

        self::assertSame('<p>echoed</p>', $this->response($report, 0)['body']);
        self::assertSame(['Content-Type: text/html; charset=UTF-8'], $this->contentTypes($report, 0));
    }

    public function testTheDefaultContentTypeComesFromPhpsSettings(): void
    {
        $report = $this->serve([['GET', '/echo-xml']]);

        // no charset outside text/*, as PHP's SAPIs do
        self::assertSame(['Content-Type: application/xml'], $this->contentTypes($report, 0));
    }

    public function testAContentTypeSetByTheAppIsKept(): void
    {
        $report = $this->serve([['GET', '/me']]);

        self::assertSame(['Content-Type: application/json'], $this->contentTypes($report, 0));
    }

    public function testDeferredWorkRunsWithItsRequest(): void
    {
        $report = $this->serve([['GET', '/defer'], ['GET', '/me']]);

        self::assertSame('deferred', $this->response($report, 0)['body']);
        self::assertSame(['/defer'], $report['deferred'] ?? null);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function withoutWorkerMode(): iterable
    {
        yield 'unset' => [[]];
        yield 'zero' => [['LEAF_WORKER' => '0']];
        yield 'off' => [['LEAF_WORKER' => 'off']];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('withoutWorkerMode')]
    public function testRefusesToServeWithoutLeafsWorkerMode(array $environment): void
    {
        $report = $this->serve([['GET', '/me']], environment: $environment, workerMode: false);

        self::assertIsString($report['reason']);
        self::assertStringContainsString('LEAF_WORKER is not true', $report['reason']);
        self::assertArrayNotHasKey('responses', $report);
    }

    public function testAnEntryScriptThatNeverRunsTheAppIsRefused(): void
    {
        $entry = __DIR__.'/Fixtures/no-run.php';
        $report = $this->serve([['GET', '/']], entry: $entry);

        self::assertSame("{$entry} did not reach app()->run().", $report['bootError'] ?? null);
        self::assertSame('LogicException: Boot the Leaf application before handling requests.', $this->response($report, 0)['error']);
    }

    /**
     * @param list<array{0: string, 1: string, 2?: array<string, string>}> $requests
     * @param array<string, string> $environment
     * @return Report
     */
    private function serve(array $requests, array $environment = [], bool $workerMode = true, ?string $entry = null): array
    {
        $pam = self::pam();
        $variables = getenv();
        unset($variables['LEAF_WORKER'], $variables['FRANKENPHP_WORKER']);
        if ($workerMode) {
            $variables['LEAF_WORKER'] = '1';
        }

        $command = [$pam, __DIR__.'/Fixtures/serve.php', json_encode($requests, JSON_THROW_ON_ERROR)];
        if ($entry !== null) {
            $command[] = $entry;
        }

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), array_merge($variables, $environment));
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), $errors.$output);

        // the report is the last line; before it, what reached the worker's stdout
        $split = strrpos($output, "\n");
        self::assertNotFalse($split, $output);

        /** @var Report $report */
        $report = json_decode(substr($output, $split + 1), true, 512, JSON_THROW_ON_ERROR);
        $report['stdout'] = substr($output, 0, $split);
        $report['stderr'] = $errors;

        return $report;
    }

    private static function pam(): string
    {
        $configured = getenv('PAM_BINARY');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory.'/pam')) {
                return $directory.'/pam';
            }
        }

        self::markTestSkipped('PAM is not installed (set PAM_BINARY or put pam on the PATH).');
    }

    /**
     * @param Report $report
     * @return Response
     */
    private function response(array $report, int $index): array
    {
        $responses = $report['responses'] ?? [];
        self::assertArrayHasKey($index, $responses, 'no response '.$index);

        return $responses[$index];
    }

    /**
     * @param Report $report
     * @return array<mixed>
     */
    private function json(array $report, int $index): array
    {
        $decoded = json_decode($this->response($report, $index)['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param Report $report
     * @return list<string>
     */
    private function contentTypes(array $report, int $index): array
    {
        return array_values(array_filter(
            $this->response($report, $index)['headers'],
            static fn (string $header): bool => stripos($header, 'content-type:') === 0,
        ));
    }
}
