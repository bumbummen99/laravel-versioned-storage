<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use SkyRaptor\LaravelVersionedStorage\Tests\Support\ProcessWait;
use SkyRaptor\LaravelVersionedStorage\Tests\Support\SubprocessFixture;
use SkyRaptor\LaravelVersionedStorage\Tests\Support\TestPaths;
use SkyRaptor\LaravelVersionedStorage\VersionedStorage;

it('waits for an in-flight read before retiring its version', function (bool $directory) {
    $fixture = new SubprocessFixture('retirement-read');
    $disk = Storage::disk('local');
    $process = null;

    try {
        $version = $directory
            ? VersionedStorage::directory('protected', fn (FilesystemAdapter $files) => $files->put('one', 'original'))
            : VersionedStorage::put('protected', 'original');

        $baseAdapter = $disk->getAdapter();
        $adapter = Mockery::mock($baseAdapter)->makePartial();
        $adapter->shouldReceive('read')->once()
            ->andReturnUsing(function (string $path) use (&$process, $fixture, $disk, $directory, $baseAdapter): string {
                $process = $fixture->start([
                    PHP_BINARY, TestPaths::root('tests/Support/cleanup-worker.php'),
                    $fixture->database, $disk->path(''), $directory ? 'retire-directory' : 'retire-file',
                ]);
                ProcessWait::until(fn (): bool => str_contains($process->getOutput(), 'transaction-started'), [$process], 10);
                ProcessWait::observe(fn (): bool => ! str_contains($process->getOutput(), 'finished'), [$process], 0.1);

                return $baseAdapter->read($path);
            });
        Storage::set('local', new FilesystemAdapter(new Filesystem($adapter), $adapter, $disk->getConfig()));

        $result = $directory
            ? VersionedStorage::directory('protected')->get('one', $version)
            : VersionedStorage::get('protected', $version);
        expect($result)->toBe('original')
            ->and($process->wait())->toBe(0, $process->getErrorOutput().$process->getOutput());

        Storage::set('local', $disk);
        expect($directory
            ? VersionedStorage::directory('protected')->exists('one', $version)
            : VersionedStorage::exists('protected', $version))->toBeFalse();

        if ($directory) {
            VersionedStorage::directory('protected')->retire();
        } else {
            VersionedStorage::retire('protected');
        }
        expect($directory
            ? VersionedStorage::directory('protected')->versions()
            : VersionedStorage::versions('protected'))->toBe([]);
    } finally {
        Storage::set('local', $disk);
        $fixture->close();
    }
})->with(['file' => false, 'directory' => true]);

it('retires a publication that commits while retirement waits for the resource lock', function (bool $directory) {
    $fixture = new SubprocessFixture('retirement-publication');
    $disk = Storage::disk('local');

    try {
        $original = $directory
            ? VersionedStorage::directory('protected', fn (FilesystemAdapter $files) => $files->put('one', 'old'))
            : VersionedStorage::put('protected', 'old');
        $stage = $directory
            ? VersionedStorage::stageDirectory('protected', fn (FilesystemAdapter $files) => $files->put('one', 'new'))
            : VersionedStorage::stage('protected', 'new');

        if ($directory) {
            VersionedStorage::directory('protected')->retire();
        } else {
            VersionedStorage::retire('protected');
        }
        expect($directory
            ? VersionedStorage::directory('protected')->exists('one', $original)
            : VersionedStorage::exists('protected', $original))->toBeFalse();

        $connection = DB::connection('retirement-publication');
        $process = null;

        $connection->transaction(function () use ($stage, $fixture, $disk, $directory, &$process): void {
            $stage->publish();
            $process = $fixture->start([
                PHP_BINARY, TestPaths::root('tests/Support/cleanup-worker.php'),
                $fixture->database, $disk->path(''), $directory ? 'retire-directory' : 'retire-file',
            ]);
            ProcessWait::until(fn (): bool => str_contains($process->getOutput(), 'transaction-started'), [$process], 10);
            ProcessWait::observe(fn (): bool => ! str_contains($process->getOutput(), 'finished'), [$process], 0.1);
        });

        expect($process->wait())->toBe(0, $process->getErrorOutput().$process->getOutput())
            ->and($directory
                ? VersionedStorage::directory('protected')->versions()
                : VersionedStorage::versions('protected'))->toBe([]);
        $disk->assertExists('protected/'.$stage->version.($directory ? '/one' : ''));
    } finally {
        $fixture->close();
    }
})->with(['file' => false, 'directory' => true]);
