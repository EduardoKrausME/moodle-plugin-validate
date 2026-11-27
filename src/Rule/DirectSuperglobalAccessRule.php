<?php

declare(strict_types=1);

namespace EduardoKraus\MoodleStringValidate\Rule;

use EduardoKraus\MoodleStringValidate\Check;
use EduardoKraus\MoodleStringValidate\ValidationContext;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Rejects direct access to PHP request superglobals in first-party PHP code.
 */
final class DirectSuperglobalAccessRule implements RuleInterface {
    public function name(): string {
        return "direct_superglobal_access";
    }

    /** @return Check[] */
    public function validate(ValidationContext $context): array {
        $checks = [];
        foreach ($this->phpFiles($context->pluginroot) as $file) {
            $source = file_get_contents($file);
            if ($source === false) {
                $checks[] = new Check(false, $this->name(), $context->relative($file), 1, "",
                    "Cannot read PHP source to check for direct request superglobal access.");
                continue;
            }

            $previous = null;
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                // A class static property is not a PHP superglobal.
                $staticproperty = is_array($previous) && $previous[0] === T_DOUBLE_COLON;
                if (!$staticproperty && is_array($token) && $token[0] === T_VARIABLE
                    && in_array($token[1], ['$_POST', '$_GET', '$_REQUEST'], true)) {
                    $checks[] = new Check(
                        false,
                        $this->name(),
                        $context->relative($file),
                        $token[2],
                        $token[1],
                        "Direct access to {$token[1]} is prohibited. Use Moodle parameter APIs or data_submitted() with explicit validation."
                    );
                }
                $previous = $token;
            }
        }

        return $checks ?: [new Check(true, $this->name(), ".", 1, "",
            "No direct access to prohibited PHP request superglobals was detected.")];
    }

    /** @return string[] */
    private function phpFiles(string $root): array {
        $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $filtered = new RecursiveCallbackFilterIterator($directory, static function (SplFileInfo $item): bool {
            if ($item->isLink()) {
                return false;
            }
            if ($item->isDir()) {
                return !in_array(strtolower($item->getFilename()),
                    [".git", "vendor", "node_modules", "thirdparty", "third_party"], true);
            }
            return $item->isFile() && strtolower($item->getExtension()) === "php";
        });
        $files = [];
        foreach (new RecursiveIteratorIterator($filtered) as $item) {
            $files[] = $item->getPathname();
        }
        sort($files);
        return $files;
    }
}
