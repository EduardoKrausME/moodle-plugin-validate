<?php

declare(strict_types=1);

/**
 * Exercise the real language normalizer using PHP strcmp() as the ordering oracle.
 */

function langNormalizerAssert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function langNormalizerRun(string $root, bool $check): array {
    $script = dirname(__DIR__) . "/.chatgpt/scripts/normalize_lang.py";
    $command = "python3 " . escapeshellarg($script)
        . ($check ? " --check " : " ") . escapeshellarg($root) . " 2>&1";
    $output = [];
    $status = 0;
    exec($command, $output, $status);
    return [$status, implode("\n", $output)];
}

function langNormalizerRemoveTree(string $directory): void {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($directory);
}

$root = sys_get_temp_dir() . "/moodle-normalize-lang-" . bin2hex(random_bytes(8));
mkdir($root . "/lang/en", 0700, true);
mkdir($root . "/lang/pt_br", 0700, true);

try {
    $prefix = "<?php\n// Language file header.\n\n";
    $suffix = "\n// End of language file.\n";
    $entries = [
        "pluginname" => <<<'PHPFILE'
$string['pluginname'] = 'Fixture';
PHPFILE
        ,
        "datatables_buttons_copy_text" => <<<'PHPFILE'
// Keep this comment with the underscore key.
$string['datatables_buttons_copy_text'] = 'Copy {$a}'; // Inline comment.
PHPFILE
        ,
        "datatables_buttons_copyKeys" => <<<'PHPFILE'
// Keep this comment with the camelCase key.
$string['datatables_buttons_copyKeys'] = 'Copy keys';
PHPFILE
        ,
        "datatables_buttons_copySuccess_" => <<<'PHPFILE'
$string['datatables_buttons_copySuccess_'] = 'Copied {$a} rows';
PHPFILE
        ,
        "datatables_buttons_copyTitle" => <<<'PHPFILE'
$string['datatables_buttons_copyTitle'] = 'Copy to clipboard';
PHPFILE
        ,
        "datatables_buttons_copySuccess1" => <<<'PHPFILE'
$string['datatables_buttons_copySuccess1'] = 'Copied one row';
PHPFILE
        ,
        "case_a" => <<<'PHPFILE'
$string['case_a'] = 'Caminho C:\\temp e d\'água';
PHPFILE
        ,
        "caseA" => <<<'PHPFILE'
$string['caseA'] = 'A distinct camelCase identifier';
PHPFILE
        ,
        "casea" => <<<'PHPFILE'
$string['casea'] = 'A distinct lowercase identifier';
PHPFILE
        ,
    ];
    $sorted = $entries;
    uksort($sorted, "strcmp");
    $expectedOrder = [
        "caseA",
        "case_a",
        "casea",
        "datatables_buttons_copyKeys",
        "datatables_buttons_copySuccess1",
        "datatables_buttons_copySuccess_",
        "datatables_buttons_copyTitle",
        "datatables_buttons_copy_text",
        "pluginname",
    ];
    langNormalizerAssert(array_keys($sorted) === $expectedOrder, "Unexpected PHP strcmp ordering.");

    $original = $prefix . implode("\n", $entries) . "\n" . $suffix;
    $expected = $prefix . implode("\n", $sorted) . "\n" . $suffix;
    $files = [
        $root . "/lang/en/local_fixture.php",
        $root . "/lang/pt_br/local_fixture.php",
    ];
    foreach ($files as $file) {
        file_put_contents($file, $original);
    }

    [$status, $output] = langNormalizerRun($root, true);
    langNormalizerAssert($status === 1, "Unsorted files must fail --check: " . $output);
    foreach ($files as $file) {
        langNormalizerAssert(file_get_contents($file) === $original, "--check modified " . $file);
    }

    [$status, $output] = langNormalizerRun($root, false);
    langNormalizerAssert($status === 0, "Normalization failed: " . $output);
    foreach ($files as $file) {
        langNormalizerAssert(
            file_get_contents($file) === $expected,
            "Normalization differs from PHP strcmp ordering or changed a value/comment: " . $file
        );
    }

    [$status, $output] = langNormalizerRun($root, true);
    langNormalizerAssert($status === 0, "Canonical files must pass --check: " . $output);
    [$status, $output] = langNormalizerRun($root, false);
    langNormalizerAssert($status === 0, "Second normalization failed: " . $output);
    foreach ($files as $file) {
        langNormalizerAssert(file_get_contents($file) === $expected, "Normalization is not idempotent.");
    }

    // Existing rejection rules must remain active even when keys need sorting.
    $invalid = [
        "duplicate language key" => <<<'PHPFILE'
<?php
$string['copyKeys'] = 'First';
$string['copyKeys'] = 'Second';
PHPFILE
        ,
        "unsupported \$string assignment" => <<<'PHPFILE'
<?php
$string['copyKeys'] = 'First' . 'Second';
PHPFILE
        ,
        "executable or unsupported content" => <<<'PHPFILE'
<?php
$string['copy_text'] = 'First';
$other = 'Do not move executable content';
$string['copyKeys'] = 'Second';
PHPFILE
        ,
        "double-quoted value" => <<<'PHPFILE'
<?php
$string['copyKeys'] = "Unsafe\nconversion";
PHPFILE
        ,
    ];
    foreach ($invalid as $diagnostic => $fixture) {
        file_put_contents($files[0], $fixture);
        foreach ([true, false] as $check) {
            [$status, $output] = langNormalizerRun($root, $check);
            langNormalizerAssert(
                $status === 1 && strpos($output, $diagnostic) !== false,
                "Unsafe input was not rejected: " . $output
            );
            langNormalizerAssert(file_get_contents($files[0]) === $fixture, "Rejected input was modified.");
        }
    }

    file_put_contents($files[0], $expected);
    mkdir($root . "/lang/pt-br");
    [$status, $output] = langNormalizerRun($root, true);
    langNormalizerAssert(
        $status === 1 && strpos($output, "invalid Moodle locale directory") !== false,
        "Invalid locale must still be rejected: " . $output
    );
    echo "Language normalization regression tests passed.\n";
} finally {
    langNormalizerRemoveTree($root);
}
