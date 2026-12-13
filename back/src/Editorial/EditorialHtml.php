<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Editorial;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** Strict editorial subset; media and embedded widgets require their own authorized contracts. */
final class EditorialHtml
{
    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = new HtmlSanitizerConfig();
        foreach (['p', 'br', 'h2', 'h3', 'h4', 'strong', 'em', 'b', 'i', 'u', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'hr'] as $element) {
            $config = $config->allowElement($element);
        }
        // A fixed safe presentation vocabulary is independent of toolbar configuration.
        $config = $config
            ->allowElement('span', ['style', 'class'])
            ->allowAttribute('class', ['span', 'p', 'h2', 'h3', 'h4', 'blockquote', 'ul', 'ol', 'li', 'pre'])
            ->allowElement('a', ['href', 'title'])
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->withAttributeSanitizer(new EditorialPresentationAttributes());
        $this->sanitizer = new HtmlSanitizer($config);
    }

    public function sanitize(string $html): string
    {
        // Bound input below the sanitizer's default maximum. Never silently truncate.
        if (strlen($html) > 20000 || !preg_match('//u', $html) || str_contains($html, "\0")) {
            throw new \InvalidArgumentException('contents.html.invalid');
        }
        return $this->sanitizer->sanitize($html);
    }
}
