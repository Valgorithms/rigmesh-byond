<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Byond\CaptureRequest;
use Valgorithms\Rigmesh\Byond\DirectorHandshake;

final class DirectorHandshakeTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    public function testParsesRequestPreparesRunDirAndWritesMarkers(): void
    {
        $req = CaptureRequest::parseLine('take verdun 4 14.0 panel');
        self::assertSame('take', $req->kind);
        self::assertSame('verdun', $req->name);
        self::assertSame(4, $req->scale);
        self::assertSame(14.0, $req->seconds);
        self::assertSame(['panel'], $req->extras);

        $root = $this->makeTempDir();
        $runDir = $root . DIRECTORY_SEPARATOR . 'run';
        $dmb = $root . DIRECTORY_SEPARATOR . 'probe.dmb';
        $rsc = $root . DIRECTORY_SEPARATOR . 'probe.rsc';
        $cfgSrc = $root . DIRECTORY_SEPARATOR . 'cfg';
        mkdir($cfgSrc, 0700, true);
        file_put_contents($dmb, 'dmb');
        file_put_contents($rsc, 'rsc');
        file_put_contents($cfgSrc . DIRECTORY_SEPARATOR . 'config.txt', "#DAYNIGHT_CLIENT_TINT\n");

        DirectorHandshake::prepareRunDirectory($runDir, $dmb, $rsc, $cfgSrc, [
            '#DAYNIGHT_CLIENT_TINT' => 'DAYNIGHT_CLIENT_TINT',
        ]);
        self::assertFileExists($runDir . DIRECTORY_SEPARATOR . 'probe.dmb');
        self::assertFileExists($runDir . DIRECTORY_SEPARATOR . 'probe.rsc');
        self::assertSame("DAYNIGHT_CLIENT_TINT\n", file_get_contents($runDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.txt'));

        file_put_contents($runDir . DIRECTORY_SEPARATOR . 'phase.json', '{"phase":"waiting_for_client"}');
        file_put_contents($runDir . DIRECTORY_SEPARATOR . 'request.txt', "take r9 4 8.0\n");
        file_put_contents($runDir . DIRECTORY_SEPARATOR . 'result.json', '{"passed":true}');

        self::assertSame('waiting_for_client', DirectorHandshake::readPhase($runDir)['phase'] ?? null);
        self::assertSame('r9', DirectorHandshake::readRequest($runDir)?->name);
        self::assertTrue(DirectorHandshake::readResult($runDir)['passed'] ?? false);

        $started = DirectorHandshake::writeTakeMarker($runDir, 'take', 'r9', 'started');
        $done = DirectorHandshake::writeTakeMarker($runDir, 'take', 'r9', 'done');
        $answer = DirectorHandshake::writeDialogAnswer($runDir, 'Confirm');
        self::assertFileExists($started);
        self::assertFileExists($done);
        self::assertSame("Confirm\n", file_get_contents($answer));
    }

    public function testRejectsTraversalNames(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CaptureRequest::parseLine('take ../evil 4 5.0');
    }

    public function testRefusesSymlinkedRequestFile(): void
    {
        $root = $this->makeTempDir();
        $real = $root . DIRECTORY_SEPARATOR . 'real.txt';
        file_put_contents($real, 'take a 4 1.0');
        $link = $root . DIRECTORY_SEPARATOR . 'request.txt';
        if (!@symlink($real, $link)) {
            self::markTestSkipped('Symlink creation is not permitted in this environment.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symlink');
        DirectorHandshake::readRequest($root);
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-byond-hs-' . bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($p) && !is_link($p)) {
                $this->removeDir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }
}
