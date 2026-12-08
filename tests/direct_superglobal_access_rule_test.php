<?php

declare(strict_types=1);

require dirname(__DIR__) . "/autoload.php";

use EduardoKraus\MoodleStringValidate\Check;
use EduardoKraus\MoodleStringValidate\Rule\DirectSuperglobalAccessRule;
use EduardoKraus\MoodleStringValidate\Validator;

function requestSuperglobalAssert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . "/moodle-request-rule-" . bin2hex(random_bytes(6));
mkdir($root . "/lang/en", 0777, true);
mkdir($root . "/classes", 0777, true);
mkdir($root . "/classes/vendor", 0777, true);
try {
    file_put_contents($root . "/version.php", '<?php $plugin->component = "local_example"; $plugin->version = 2026112700;');
    file_put_contents($root . "/lang/en/local_example.php", '<?php $string["pluginname"] = "Example";');
    $validator = new Validator([new DirectSuperglobalAccessRule()]);
    $valid = <<<'PHPFILE'
<?php
// $_POST["id"]
/** $_GET["id"] */
$example = '$_REQUEST["id"]';
$escaped = "\$_POST";
$id = required_param("id", PARAM_INT);
$responses = data_submitted();
$files = $_FILES;
$server = $_SERVER;
$session = $_SESSION;
$cookie = $_COOKIE;
$other = $_POSTFIX;
$property = Example::$_POST;
PHPFILE;
    file_put_contents($root . "/index.php", $valid);
    file_put_contents($root . "/classes/vendor/ignored.php", '<?php $id = $_GET["id"];');
    requestSuperglobalAssert($validator->validate($root) === [], "Valid input APIs, literal examples and third-party files must pass.");

    $invalid = <<<'PHPFILE'
<?php
$responses = $_POST["responses"] ?? [];
$id = $_GET["id"];
if (isset($_REQUEST["action"])) {}
foreach ($_POST as $key => $value) {}
$_GET["id"] = 1;
echo "{$_REQUEST['action']}";
PHPFILE;
    file_put_contents($root . "/classes/input.php", $invalid);
    $checks = $validator->validateDetailed($root);
    requestSuperglobalAssert(count($checks) === 6, "Expected six direct accesses.");
    requestSuperglobalAssert(array_column($checks, "line") === [2, 3, 4, 5, 6, 7], "Unexpected source lines.");
    requestSuperglobalAssert(array_column($checks, "key") === [
        '$_POST', '$_GET', '$_REQUEST', '$_POST', '$_GET', '$_REQUEST'
    ], "Unexpected superglobals.");
    foreach ($checks as $check) {
        requestSuperglobalAssert($check->isError() && $check->file === "classes/input.php"
            && $check->rule === "direct_superglobal_access", "Invalid error metadata.");
    }
    requestSuperglobalAssert(count($validator->validate($root)) === 6, "Direct access must fail validation.");
    requestSuperglobalAssert(!$validator->validateResult($root)->isSuccessful(), "Structured result must fail.");

    $registered = array_values(array_filter((new Validator())->validateDetailed($root),
        static fn(Check $check): bool => $check->rule === "direct_superglobal_access"));
    requestSuperglobalAssert(count($registered) === 6, "Rule must be registered in the default validator.");

    // Allow only the Moodle PHPUnit fixture that seeds the current session key.
    mkdir($root . "/tests", 0777, true);
    $fixture = <<<'PHPFILE'
<?php
$_POST["sesskey"] = sesskey();
$_POST['sesskey'] = sesskey();
PHPFILE;
    file_put_contents($root . "/tests/session_test.php", $fixture);
    requestSuperglobalAssert(count($validator->validate($root)) === 6, "Session fixtures in test files must pass.");

    file_put_contents($root . "/classes/session.php", $fixture);
    requestSuperglobalAssert(count($validator->validate($root)) === 8, "Session fixtures in production code must fail.");
    unlink($root . "/classes/session.php");

    file_put_contents($root . "/tests/session_test.php", <<<'PHPFILE'
<?php
$_POST["sesskey"] = sesskey();
$key = $_POST["sesskey"];
$_POST["sesskey"] = $untrusted;
$_POST["id"] = 1;
$id = $_GET["id"];
PHPFILE
    );
    requestSuperglobalAssert(count($validator->validate($root)) === 10, "Other test superglobal accesses must fail.");
    unlink($root . "/tests/session_test.php");

    // This prohibition is not a configurable exception.
    requestSuperglobalAssert(count($validator->validate($root, "en", true, ["direct_superglobal_access"])) === 6,
        "Direct request access must not be suppressed by --ignore.");
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}

echo "Direct request superglobal access tests passed.\n";
