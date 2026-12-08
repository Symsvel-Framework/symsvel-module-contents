<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Editorial;

/** Ordered plain-text questions and answers for one immutable localized revision. */
final class FaqItems
{
    /** @return list<array{question:string,answer:string}> */
    public static function normalize(array $items): array
    {
        if (!array_is_list($items) || $items === [] || count($items) > 100) {
            throw new \InvalidArgumentException('contents.faq.invalid');
        }

        $result = [];
        foreach ($items as $item) {
            if (!is_array($item) || count($item) !== 2
                || !is_string($item['question'] ?? null) || !is_string($item['answer'] ?? null)) {
                throw new \InvalidArgumentException('contents.faq.invalid');
            }
            $question = trim($item['question']);
            $answer = trim(str_replace(["\r\n", "\r"], "\n", $item['answer']));
            if ($question === '' || $answer === '' || strlen($question) > 500 || strlen($answer) > 8000
                || !preg_match('//u', $question) || !preg_match('//u', $answer)
                || preg_match('/[\x00-\x1f\x7f]/', $question)
                || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $answer)) {
                throw new \InvalidArgumentException('contents.faq.invalid');
            }
            $result[] = ['question' => $question, 'answer' => $answer];
        }

        if (strlen(self::html($result)) > 20000) {
            throw new \InvalidArgumentException('contents.faq.invalid');
        }
        return $result;
    }

    /** Plain text is escaped before it can enter the editorial HTML sanitizer. */
    public static function html(array $items): string
    {
        $html = '';
        foreach ($items as $item) {
            $question = htmlspecialchars($item['question'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $answer = htmlspecialchars($item['answer'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= '<h2>'.$question.'</h2><p>'.str_replace("\n", '<br>', $answer).'</p>';
        }
        return $html;
    }

    public static function decode(?string $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $items = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($items)) {
            throw new \InvalidArgumentException('contents.faq.invalid');
        }
        return self::normalize($items);
    }
}
