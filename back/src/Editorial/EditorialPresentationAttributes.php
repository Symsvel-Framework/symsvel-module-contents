<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Editorial;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/** Fixed presentation vocabulary. Project toolbar settings cannot weaken this boundary. */
final class EditorialPresentationAttributes implements AttributeSanitizerInterface
{
    public function getSupportedElements(): ?array
    {
        return null;
    }

    public function getSupportedAttributes(): ?array
    {
        return ['class', 'style'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ($attribute === 'class') {
            if (strlen($value) > 512) {
                return null;
            }
            $classes = preg_split('/[ \t\r\n\f]+/', trim($value, " \t\r\n\f"), -1, PREG_SPLIT_NO_EMPTY);
            if (!$classes || count($classes) > 8) {
                return null;
            }
            foreach ($classes as $class) {
                if (!preg_match('/\Aeditorial-[a-z0-9][a-z0-9-]{0,62}\z/D', $class)) {
                    return null;
                }
            }

            return implode(' ', array_unique($classes));
        }
        // Never allow arbitrary CSS. Reject the entire attribute on any unsupported declaration.
        if ($attribute !== 'style' || $element !== 'span' || strlen($value) > 128) {
            return null;
        }
        $declarations = explode(';', rtrim(trim($value, " \t\r\n\f"), ';'));
        $colors = [];
        foreach ($declarations as $declaration) {
            if (!preg_match('/\A[ \t\r\n\f]*(color|background-color)[ \t\r\n\f]*:[ \t\r\n\f]*(#[a-fA-F0-9]{6})[ \t\r\n\f]*\z/D', $declaration, $matches)
                || isset($colors[$matches[1]])) {
                return null;
            }
            $colors[$matches[1]] = strtolower($matches[2]);
        }

        $parts = [];
        foreach (['color', 'background-color'] as $name) {
            if (isset($colors[$name])) {
                $parts[] = $name.': '.$colors[$name];
            }
        }

        return $parts === [] ? null : implode('; ', $parts);
    }
}
