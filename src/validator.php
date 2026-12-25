<?php
declare(strict_types=1);

/**
 * Validate generated files inside the project sandbox.
 * Returns ['ok' => bool, 'log' => string[]] (also numeric 0/1 for
 * list destructuring). Only fixed commands run, always with
 * escapeshellarg() on the file path — user input never reaches a shell.
 */

function validator_run(string $command): array
{
    $output = [];
    $code = 1;
    exec($command . ' 2>&1', $output, $code);
    return [$code, $output];
}

function validator_has_binary(string $binary): bool
{
    // $binary is only ever a hard-coded literal from this file.
    [, $out] = validator_run('command -v ' . escapeshellarg($binary));
    return $out !== [] && trim($out[0]) !== '';
}

function validator_files(string $dir, string $extension): array
{
    $found = [];
    if (!is_dir($dir)) {
        return $found;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === $extension) {
            $found[] = $file->getPathname();
        }
    }
    sort($found);
    return $found;
}

function validator_json_file(string $path, string $label, array &$log): ?array
{
    if (!is_file($path)) {
        $log[] = "FAIL {$label} missing";
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        $log[] = "FAIL {$label} is not valid JSON";
        return null;
    }
    $log[] = "OK   {$label} valid JSON";
    return $data;
}

/**
 * @return array{ok:bool,log:string[],0:bool,1:string[]}
 */
function validate_project(string $type, string $filesDir): array
{
    $log = [];
    $ok = true;
    $fail = static function (string $line) use (&$log, &$ok): void {
        $log[] = 'FAIL ' . $line;
        $ok = false;
    };

    if (!is_dir($filesDir)) {
        $fail('sandbox files directory does not exist');
        return ['ok' => false, 'log' => $log, 0 => false, 1 => $log];
    }
    $count = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($filesDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file->isFile()) {
            $count++;
        }
    }
    if ($count === 0) {
        $fail('no files were generated');
        return ['ok' => false, 'log' => $log, 0 => false, 1 => $log];
    }
    $log[] = "OK   {$count} file(s) in sandbox";

    switch ($type) {
        case 'discord-js':
            $pkg = validator_json_file($filesDir . '/package.json', 'package.json', $log);
            if ($pkg === null) {
                $ok = false;
            } elseif (empty($pkg['dependencies']['discord.js'])) {
                $fail('package.json has no discord.js dependency');
            } else {
                $log[] = 'OK   discord.js ' . $pkg['dependencies']['discord.js'];
            }
            if (!is_file($filesDir . '/src/index.js')) {
                $fail('src/index.js missing');
            }
            $jsFiles = validator_files($filesDir, 'js');
            if (validator_has_binary('node')) {
                foreach ($jsFiles as $js) {
                    [$code, $out] = validator_run('node --check ' . escapeshellarg($js));
                    $rel = substr($js, strlen($filesDir) + 1);
                    if ($code !== 0) {
                        $fail("node --check {$rel}: " . implode(' ', array_slice($out, 0, 3)));
                    } else {
                        $log[] = "OK   node --check {$rel}";
                    }
                }
            } else {
                $log[] = 'SKIP node not found on server — JS syntax not checked';
            }
            break;

        case 'discord-py':
            if (!is_file($filesDir . '/bot.py')) {
                $fail('bot.py missing');
            }
            if (!is_file($filesDir . '/requirements.txt')) {
                $fail('requirements.txt missing');
            } else {
                $log[] = 'OK   requirements.txt present';
            }
            if (validator_has_binary('python3')) {
                foreach (validator_files($filesDir, 'py') as $py) {
                    [$code, $out] = validator_run('python3 -m py_compile ' . escapeshellarg($py));
                    $rel = substr($py, strlen($filesDir) + 1);
                    if ($code !== 0) {
                        $fail("py_compile {$rel}: " . implode(' ', array_slice($out, 0, 3)));
                    } else {
                        $log[] = "OK   py_compile {$rel}";
                    }
                }
                // py_compile leaves __pycache__ behind; keep the sandbox clean.
                foreach (validator_files($filesDir, 'pyc') as $pyc) {
                    @unlink($pyc);
                    @rmdir(dirname($pyc));
                }
            } else {
                $log[] = 'SKIP python3 not found on server — Python syntax not checked';
            }
            break;

        case 'chrome-extension':
            $manifest = validator_json_file($filesDir . '/manifest.json', 'manifest.json', $log);
            if ($manifest === null) {
                $ok = false;
                break;
            }
            if ((int) ($manifest['manifest_version'] ?? 0) !== 3) {
                $fail('manifest_version must be 3 (MV3)');
            } else {
                $log[] = 'OK   manifest_version 3';
            }
            $popup = $manifest['action']['default_popup'] ?? null;
            if (is_string($popup) && !is_file($filesDir . '/' . $popup)) {
                $fail("popup file {$popup} missing");
            } elseif (is_string($popup)) {
                $log[] = "OK   popup {$popup} present";
            }
            $worker = $manifest['background']['service_worker'] ?? null;
            if (is_string($worker) && !is_file($filesDir . '/' . $worker)) {
                $fail("service worker {$worker} missing");
            } elseif (is_string($worker)) {
                $log[] = "OK   service worker {$worker} present";
            }
            break;

        case 'paper-plugin':
            // Structure check only — compiling needs Maven + Paper API,
            // which we deliberately do not run inside the sandbox.
            foreach (['pom.xml', 'src/main/resources/plugin.yml', 'src/main/resources/config.yml'] as $needed) {
                if (!is_file($filesDir . '/' . $needed)) {
                    $fail("{$needed} missing");
                } else {
                    $log[] = "OK   {$needed} present";
                }
            }
            $java = validator_files($filesDir, 'java');
            if ($java === []) {
                $fail('no Java source file found');
            } else {
                $log[] = 'OK   Java source: ' . substr($java[0], strlen($filesDir) + 1);
            }
            $pluginYml = is_file($filesDir . '/src/main/resources/plugin.yml')
                ? (string) file_get_contents($filesDir . '/src/main/resources/plugin.yml') : '';
            if ($pluginYml !== '' && !preg_match('/^main:\s*\S+/m', $pluginYml)) {
                $fail('plugin.yml has no main class');
            } elseif ($pluginYml !== '') {
                $log[] = 'OK   plugin.yml main class declared';
            }
            $log[] = 'NOTE structure check only — build the jar with: mvn package';
            break;

        case 'web-app':
        default:
            $index = $filesDir . '/index.html';
            if (!is_file($index)) {
                $fail('index.html missing');
                break;
            }
            $html = (string) file_get_contents($index);
            if (!preg_match('/<html[\s>]/i', $html) || !preg_match('/<\/html>/i', $html)) {
                $fail('index.html has no complete <html>…</html> structure');
            } else {
                $log[] = 'OK   index.html structure complete';
            }
            if (preg_match_all('/(?:href|src)="([^"#]+)"/i', $html, $m)) {
                foreach (array_unique($m[1]) as $ref) {
                    if (preg_match('#^(https?:)?//#i', $ref) || str_starts_with($ref, 'data:')) {
                        continue;
                    }
                    if (!is_file($filesDir . '/' . $ref)) {
                        $fail("referenced file {$ref} missing");
                    } else {
                        $log[] = "OK   referenced {$ref} present";
                    }
                }
            }
            break;
    }

    $log[] = $ok ? 'Validation passed.' : 'Validation FAILED.';
    return ['ok' => $ok, 'log' => $log, 0 => $ok, 1 => $log];
}
