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

            $relative = $context->relative($file);
            $istest = preg_match('~(?:^|/)tests/(?:[^/]+/)*[^/]+_test\.php$~', $relative) === 1;
            $tokens = array_values(array_filter(token_get_all($source), static function ($token): bool {
                return !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
            }));
            $previous = null;
            foreach ($tokens as $index => $token) {
                // A class static property is not a PHP superglobal.
                $staticproperty = is_array($previous) && $previous[0] === T_DOUBLE_COLON;
                if (!$staticproperty && is_array($token) && $token[0] === T_VARIABLE
                    && in_array($token[1], ['$_POST', '$_GET', '$_REQUEST'], true)
                    && !($istest && $this->isSesskeyFixture($tokens, $index))) {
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

    /**
     * PHPUnit can seed the request with the current session key, without reading user input.
     * Only the exact assignment to the POST sesskey is allowed in test files.
     *
     * @param array $tokens Significant PHP tokens.
     * @param int $index Index of the superglobal token.
     */
    private function isSesskeyFixture(array $tokens, int $index): bool {
        $parts = array_map(static function ($token): string {
            return is_array($token) ? $token[1] : $token;
        }, array_slice($tokens, $index, 9));
        return $parts === ['$_POST', '[', '"sesskey"', ']', '=', 'sesskey', '(', ')', ';']
            || $parts === ['$_POST', '[', "'sesskey'", ']', '=', 'sesskey', '(', ')', ';'];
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
