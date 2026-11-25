<?php

declare(strict_types=1);

namespace EduardoKraus\MoodleStringValidate\Rule;

use EduardoKraus\MoodleStringValidate\Check;
use EduardoKraus\MoodleStringValidate\ValidationContext;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Class MustacheUrlRule.
 */
final class MustacheUrlRule implements RuleInterface {
    /**
     * Method name.
     *
     * @return string Return value.
     */
    public function name(): string {
        return 'mustacheurl';
    }

    /** @return Check[] */
    public function validate(ValidationContext $context): array {
        if ($context->ignores($this->name())) {
            return [new Check(true, $this->name(), '.', 1, '', 'Mustache URL check ignored by configuration.')];
        }

        $checks = [];

        foreach ($this->mustacheFiles($context->pluginroot) as $file) {
            $contents = file_get_contents($file);
            if ($contents === false) {
                continue;
            }

            [$markup, $variables] = $this->scanMustache($contents);
            foreach ($this->urlAttributes($markup) as [$attribute, $offset, $length, $quoted]) {
                foreach ($variables as [$position, $size, $expression, $raw]) {
                    if ($position >= $offset + $length) {
                        break;
                    }
                    if ($position < $offset || $position + $size > $offset + $length) {
                        continue;
                    }

                    $line = $this->lineFromOffset($contents, $position);
                    if (!$quoted) {
                        $checks[] = new Check(
                            false,
                            $this->name(),
                            $context->relative($file),
                            $line,
                            $expression,
                            "Dynamic Mustache {$attribute} values must be enclosed in HTML attribute quotes.",
                        );
                    } else if ($raw) {
                        $checks[] = Check::warning(
                            $this->name(),
                            $context->relative($file),
                            $line,
                            "Unescaped Mustache {$attribute} interpolation may allow attribute injection or XSS. " .
                            "Prefer escaped interpolation; use raw output only for values already escaped for this HTML context.",
                            $expression,
                        );
                    }
                }
            }
        }

        if ($checks === []) {
            return [new Check(
                true,
                $this->name(),
                '.',
                1,
                '',
                "Mustache href/src attributes use quoted, escaped interpolation.",
            )];
        }

        return $checks;
    }

    /**
     * Mask template tags while keeping byte offsets and collecting variable interpolations.
     * Respect delimiter changes so that, for example, Angular expressions in Moodle App
     * templates are not mistaken for Mustache variables.
     *
     * @return array{0:string,1:array}
     */
    private function scanMustache(string $contents): array {
        $open = "{{";
        $close = "}}";
        $cursor = 0;
        $markup = "";
        $variables = [];
        while (($start = strpos($contents, $open, $cursor)) !== false) {
            $markup .= substr($contents, $cursor, $start - $cursor);
            $triple = $open === "{{" && substr($contents, $start, 3) === "{{{";
            $opening = $triple ? "{{{" : $open;
            $closing = $triple ? "}}}" : $close;
            $body = $start + strlen($opening);
            $end = strpos($contents, $closing, $body);
            if ($end === false) {
                return [$markup . substr($contents, $start), $variables];
            }
            $cursor = $end + strlen($closing);
            $length = $cursor - $start;
            $expression = trim(substr($contents, $body, $end - $body));
            $sigil = substr($expression, 0, 1);
            $raw = $triple || $sigil === "&";
            if ($raw && !$triple) {
                $expression = trim(substr($expression, 1));
            }
            $variable = $expression !== "" && ($raw || strpos("!#^/>=<", $sigil) === false);
            if ($variable) {
                $variables[] = [$start, $length, $expression, $raw];
            } else if ($sigil === "=" && preg_match('/^=\s*(\S+)\s+(\S+)\s*=$/', $expression, $delimiters)) {
                [$unused, $open, $close] = $delimiters;
            }

            // Variable placeholders must not introduce quotes, spaces or angle brackets.
            $markup .= str_repeat($variable ? "x" : " ", $length);
        }

        return [$markup . substr($contents, $cursor), $variables];
    }

    /**
     * Collect exact href and src attributes in HTML start tags, not text, comments,
     * data-src, attribute contents or the body of raw-text elements.
     *
     * @return array
     */
    private function urlAttributes(string $markup): array {
        $attributes = [];
        $tagpattern = <<<'REGEX'
~<!--.*?(?:-->|$)|<([a-z][a-z0-9:-]*)(?=[\s/>])(?:[^<>"']++|"[^"]*"|'[^']*')*+>~is
REGEX;
        $attributepattern = <<<'REGEX'
~\s+([^\s=/"'<>]+)(?:\s*=\s*(?:(["'])(.*?)\2|([^\s>]+)))?~s
REGEX;
        preg_match_all($tagpattern, $markup, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $skipUntil = 0;
        foreach ($tags as $tag) {
            [$html, $start] = $tag[0];
            if ($start < $skipUntil || !isset($tag[1])) {
                continue;
            }
            $name = strtolower($tag[1][0]);
            $nameEnd = strlen($tag[1][0]) + 1;
            preg_match_all(
                $attributepattern,
                substr($html, $nameEnd, -1),
                $matches,
                PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL
            );
            foreach ($matches as $match) {
                $attribute = strtolower($match[1][0]);
                if ($attribute !== "href" && $attribute !== "src") {
                    continue;
                }
                $quoted = $match[2][0] !== null;
                [$value, $offset] = $quoted ? $match[3] : $match[4];
                if ($value !== null) {
                    $attributes[] = [$attribute, $start + $nameEnd + $offset, strlen($value), $quoted];
                }
            }
            if (in_array($name, ["script", "style", "textarea", "title", "xmp", "iframe", "noembed", "noframes"], true)) {
                $endpattern = "~</" . $name . "\s*>~i";
                $skipUntil = preg_match($endpattern, $markup, $end, PREG_OFFSET_CAPTURE, $start + strlen($html))
                    ? $end[0][1] + strlen($end[0][0]) : strlen($markup);
            }
        }
        return $attributes;
    }

    /** @return string[] */
    private function mustacheFiles(string $root): array {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if (!$item->isFile() || strtolower($item->getExtension()) !== 'mustache') {
                continue;
            }

            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1));
            if (str_starts_with($relative, 'vendor/') || str_starts_with($relative, '.git/')) {
                continue;
            }

            $files[] = $item->getPathname();
        }

        sort($files);
        return $files;
    }

    /**
     * Method lineFromOffset.
     *
     * @param string $contents Parameter contents.
     * @param int $offset Parameter offset.
     * @return int Return value.
     */
    private function lineFromOffset(string $contents, int $offset): int {
        return substr_count(substr($contents, 0, $offset), "\n") + 1;
    }
}
