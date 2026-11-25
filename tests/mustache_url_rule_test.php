<?php

declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use EduardoKraus\MoodleStringValidate\Validator;

$root = sys_get_temp_dir() . '/moodle-string-validate-mustache-url-' . bin2hex(random_bytes(6));
mkdir($root . '/lang/en', 0777, true);
mkdir($root . '/templates', 0777, true);

file_put_contents($root . '/version.php', <<<'PHPFILE'
<?php
$plugin->component = 'local_example';
$plugin->version = 2026091500;
PHPFILE);
file_put_contents($root . '/LICENSE', "GNU GPL v3 or later\n");
file_put_contents($root . '/README.md', "# Example\n");
file_put_contents($root . '/lang/en/local_example.php', <<<'PHPFILE'
<?php
$string['pluginname'] = 'Example';
PHPFILE);
file_put_contents($root . '/templates/example.mustache', <<<'MUSTACHE'
<a href="{{config.url}}">Escaped URL</a>
<a href='{{.}}'>Escaped dot</a>
<img src="{{config.url}}" alt="Escaped src">
<img src="{{.}}" alt="Escaped dot">
<a href="{{{config.url}}}">Raw href</a>
<a href="{{& .}}">Raw ampersand</a>
<img src="/files/{{{filename}}}?token={{token}}" alt="Raw path">
<img src='{{& config.url}}' alt="Raw src">
<a data-href="{{{ignored}}}" data-src="{{{ignored}}}">Data attributes</a>
<span>{{{html}}}</span>
<a href="/course/view.php?id={{id}}&amp;token={{token}}">Escaped mixed URL</a>
<a href={{url}}>Unquoted escaped</a>
<img SRC={{{url}}} alt="Unquoted raw">
<a title=' href="{{{ignored}}}" ' href="{{url}}">Attribute text</a>
<!-- <img src="{{{ignored}}}"> -->
{{! <a href="literal">Comment</a> }}
{{!
  <img src="literal">
}}
<script src="{{scripturl}}">const example = '<img src="{{{ignored}}}">';</script>
<style>.example::after {content:'<a href="{{{ignored}}}">';}</style>
<textarea><a href="{{{ignored}}}"></textarea>
<a href="{{#hasurl}}{{url}}{{/hasurl}}">Section</a>
<a
  HREF="{{{multiline}}}">Multiline</a>
{{=<% %>=}}
<a href="<%url%>">Escaped custom delimiter</a>
<img src="<%&rawurl%>">
<a href="{{{angular}}}">Not Mustache</a>
<%={{ }}=%>
<a href="{{url}}">Restored delimiter</a>
<img src="{{{after}}}">
MUSTACHE);

// Vendor and Git metadata must remain outside the scan.
foreach (["vendor", ".git"] as $directory) {
    mkdir($root . "/" . $directory);
    file_put_contents($root . "/" . $directory . "/ignored.mustache", '<a href={{ignored}}>');
}

try {
    $validator = new Validator();
    $ignored = $validator->validateDetailed($root, "en", true, ["mustacheurl"]);
    $ignoreddiagnostics = array_filter(
        $ignored,
        static fn($check): bool => $check->rule === "mustacheurl" && ($check->isError() || $check->isWarning())
    );
    if ($ignoreddiagnostics !== []) {
        throw new RuntimeException("Mustache URL ignore option did not suppress the rule.");
    }

    $checks = $validator->validateDetailed($root);
    $diagnostics = array_values(array_filter(
        $checks,
        static fn($check): bool => $check->rule === "mustacheurl" && ($check->isError() || $check->isWarning())
    ));
    $actual = array_map(
        static fn($check): array => [$check->line, $check->key, $check->severity],
        $diagnostics
    );
    $expected = [
        [5, "config.url", "warning"],
        [6, ".", "warning"],
        [7, "filename", "warning"],
        [8, "config.url", "warning"],
        [12, "url", "error"],
        [13, "url", "error"],
        [25, "multiline", "warning"],
        [28, "rawurl", "warning"],
        [32, "after", "warning"],
    ];
    if ($actual !== $expected) {
        throw new RuntimeException("Unexpected diagnostics: " . var_export($actual, true));
    }

    // A query string is preserved by one HTML-escape/attribute-decode round trip.
    // This is a PHP-level check; a real browser DOM regression is optional below.
    $url = "https://example.com/video?signature=a%2Fb%3D&expires=123&name=O'Reilly";
    $escaped = htmlspecialchars($url, ENT_QUOTES, "UTF-8");
    if (html_entity_decode($escaped, ENT_QUOTES, "UTF-8") !== $url || !str_contains($escaped, "&amp;")) {
        throw new RuntimeException("HTML escaping changed the signed URL.");
    }
    $malicious = 'https://example.com/video" data-injected="yes';
    $safe = htmlspecialchars($malicious, ENT_QUOTES, "UTF-8");
    if (str_contains($safe, '"') || html_entity_decode($safe, ENT_QUOTES, "UTF-8") !== $malicious) {
        throw new RuntimeException("HTML attribute escaping did not protect quote boundaries.");
    }
    if (class_exists(DOMDocument::class)) {
        $document = new DOMDocument();
        $document->loadHTML('<a href="' . $escaped . '">link</a>');
        $anchor = $document->getElementsByTagName("a")->item(0);
        if ($anchor->getAttribute("href") !== $url) {
            throw new RuntimeException("HTML parser did not preserve the signed URL.");
        }
        $document->loadHTML('<a href="' . $safe . '">link</a>');
        $anchor = $document->getElementsByTagName("a")->item(0);
        if ($anchor->hasAttribute("data-injected") || $anchor->getAttribute("href") !== $malicious) {
            throw new RuntimeException("Escaped value introduced a new HTML attribute.");
        }
    }

    file_put_contents($root . "/templates/example.mustache", '<a href="{{url}}">Safe</a>');
    $checks = $validator->validateDetailed($root);
    $safechecks = array_values(array_filter($checks, static fn($check): bool => $check->rule === "mustacheurl"));
    if (count($safechecks) !== 1 || $safechecks[0]->severity !== "ok") {
        throw new RuntimeException("Escaped attributes should pass without diagnostics.");
    }
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}

echo "Mustache URL rule test passed.\n";
