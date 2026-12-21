<?php

/*
 * One-shot deploy runner for GoDaddy cPanel hosting without shell access.
 *
 * deploy.sh uploads this file under a random name into public_html/admin, requests it once over HTTPS
 * and it deletes itself. It:
 *   1. puts the running app into maintenance mode,
 *   2. unpacks ~/seth-release.zip next to the app, carrying over the database and storage/,
 *   3. swaps the new release in (the previous one is kept until the end, for rollback),
 *   4. copies the public files into public_html/admin,
 *   5. runs migrations (and the first-time seeder), caches config/routes/views.
 */

declare(strict_types=1);

ignore_user_abort(true);
set_time_limit(600);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
while (ob_get_level() > 0) {
    ob_end_flush();
}

$home = dirname(__DIR__, 2);
$public = __DIR__;
$appDir = $home.'/seth-panel';
$newDir = $home.'/seth-panel-new';
$oldDir = $home.'/seth-panel-old';
$zipFile = $home.'/seth-release.zip';

function say(string $message): void
{
    echo $message, "\n";
    flush();
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }
    if (! is_dir($path)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}

function copyTree(string $from, string $to): void
{
    if (! is_dir($to)) {
        mkdir($to, 0755, true);
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($items as $item) {
        $target = $to.'/'.substr($item->getPathname(), strlen($from) + 1);
        if ($item->isDir()) {
            is_dir($target) || mkdir($target, 0755, true);
        } else {
            copy($item->getPathname(), $target);
        }
    }
}

function maintenance(string $appDir, bool $down): void
{
    $file = $appDir.'/storage/framework/down';
    if ($down && is_dir(dirname($file))) {
        file_put_contents($file, json_encode([
            'except' => [], 'redirect' => null, 'retry' => 15, 'refresh' => 15,
            'secret' => null, 'status' => 503, 'template' => null,
        ]));
    } elseif (! $down && is_file($file)) {
        unlink($file);
    }
}

$swapped = false;

try {
    say('PHP '.PHP_VERSION);
    if (PHP_VERSION_ID < 80300) {
        throw new RuntimeException('PHP 8.3 or newer is needed. Check the AddHandler line in public_html/admin/.htaccess.');
    }

    $firstInstall = ! is_file($appDir.'/database/database.sqlite');
    say($firstInstall ? 'First install' : 'Updating existing install');

    $zip = new ZipArchive;
    if ($zip->open($zipFile) !== true) {
        throw new RuntimeException("Cannot open {$zipFile}");
    }
    removeTree($newDir);
    mkdir($newDir, 0750);
    if (! $zip->extractTo($newDir)) {
        throw new RuntimeException('Could not extract the release');
    }
    $zip->close();
    say('Release extracted');

    if (! $firstInstall) {
        maintenance($appDir, true);
        copy($appDir.'/database/database.sqlite', $newDir.'/database/database.sqlite');
        removeTree($newDir.'/storage');
        copyTree($appDir.'/storage', $newDir.'/storage');
        say('Database and storage carried over');
    } else {
        touch($newDir.'/database/database.sqlite');
    }
    chmod($newDir.'/.env', 0600);
    chmod($newDir.'/database', 0750);

    removeTree($oldDir);
    if (is_dir($appDir)) {
        rename($appDir, $oldDir);
    }
    rename($newDir, $appDir);
    $swapped = true;
    say('New release in place');

    foreach (['.htaccess', 'index.php', 'favicon.ico', 'robots.txt', 'css', 'js', 'fonts'] as $item) {
        $source = $appDir.'/public/'.$item;
        if (is_dir($source)) {
            removeTree($public.'/'.$item);
            copyTree($source, $public.'/'.$item);
        } elseif (is_file($source)) {
            copy($source, $public.'/'.$item);
        }
    }
    say('Public files copied');

    // Make Laravel register its console commands as if run from a terminal (some, like icons:cache, only exist there).
    $_SERVER['APP_RUNNING_IN_CONSOLE'] = $_ENV['APP_RUNNING_IN_CONSOLE'] = 'true';
    putenv('APP_RUNNING_IN_CONSOLE=true');

    require $appDir.'/vendor/autoload.php';
    /** @var Illuminate\Foundation\Application $app */
    $app = require $appDir.'/bootstrap/app.php';
    $app->usePublicPath($public);
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

    $artisan = function (string $command, array $arguments = []) use ($kernel): void {
        $code = $kernel->call($command, $arguments);
        $output = trim($kernel->output());
        say("$ artisan {$command}".($output !== '' ? "\n".$output : ''));
        if ($code !== 0) {
            throw new RuntimeException("artisan {$command} failed");
        }
    };

    $artisan('config:clear');
    $artisan('migrate', ['--force' => true]);

    $logins = $appDir.'/seed-logins.env';
    if ($firstInstall) {
        // Passwords chosen on the deploying computer; the seeder reads them from the environment.
        foreach (is_file($logins) ? file($logins, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            [$key, $value] = array_map('trim', explode('=', $line, 2)) + [1 => ''];
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
        $artisan('db:seed', ['--force' => true]);
        say('SEEDED');
    }
    is_file($logins) && unlink($logins);

    $artisan('optimize');
    $artisan('filament:optimize');

    maintenance($appDir, false);
    removeTree($oldDir);
    say('DEPLOY OK');
} catch (Throwable $e) {
    say('DEPLOY FAILED: '.$e->getMessage());
    if ($swapped && is_dir($oldDir)) {
        removeTree($appDir.'-failed');
        rename($appDir, $appDir.'-failed');
        rename($oldDir, $appDir);
        say('Rolled back to the previous release (failed one kept in seth-panel-failed)');
    }
    maintenance($appDir, false);
} finally {
    is_file($zipFile) && unlink($zipFile);
    unlink(__FILE__);
}
