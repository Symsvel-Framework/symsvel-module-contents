<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Editorial;

use Symfony\Component\String\UnicodeString;

/** Plain-text editorial names and alternatives; no physical file mutation. */
final class ImageMetadata
{
    /** @return list<array{id:string,name:string,alt:string}> */
    public static function normalize(array $items): array
    {
        if (!array_is_list($items) || count($items) > 51) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item) || count($item) !== 3 || !isset($item['id'], $item['name'], $item['alt'])
                || !is_string($item['id']) || !preg_match('/\A[0-9a-f]{32}\z/D', $item['id'])
                || isset($result[$item['id']]) || !is_string($item['name']) || !is_string($item['alt'])) {
                throw new \InvalidArgumentException('contents.documents.invalid');
            }
            $name = $item['name'];
            $alt = $item['alt'];
            if (strlen($name) > 255 || strlen($alt) > 2048 || !preg_match('//u', $name) || !preg_match('//u', $alt)
                || preg_match('/[\p{Cc}]/u', $name.$alt)
                || strpbrk($name, '/\\:*?"<>|') !== false) {
                throw new \InvalidArgumentException('contents.documents.invalid');
            }
            $name = (new UnicodeString($name))->trim()->toString();
            $alt = (new UnicodeString($alt))->trim()->toString();
            if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255
                || (new UnicodeString($alt))->length() > 512) {
                throw new \InvalidArgumentException('contents.documents.invalid');
            }
            $result[$item['id']] = ['id'=>$item['id'], 'name'=>$name, 'alt'=>$alt];
        }
        ksort($result);
        return array_values($result);
    }

    /** Verify ownership, raster type, membership and case-insensitive name uniqueness. */
    public static function assertSelection(array $metadata, array $rows, array $imageTypes): void
    {
        $names = array_column($metadata, 'name', 'id');
        $seen = [];
        foreach ($rows as $row) {
            if (!in_array($row['mime_type'], $imageTypes, true)) continue;
            $id = $row['id'];
            $edited = array_key_exists($id, $names);
            $name = (new UnicodeString($names[$id] ?? $row['original_name']))->trim()->lower()->toString();
            if (array_key_exists($name, $seen) && ($edited || $seen[$name])) {
                throw new \DomainException('contents.documents.duplicate_name');
            }
            $seen[$name] = $edited;
            unset($names[$id]);
        }
        if ($names !== []) throw new \InvalidArgumentException('contents.documents.invalid');
    }

    /** Keep originalName and hash unchanged; old proofs retain their exact shape. */
    public static function present(array $item, array $metadata): array
    {
        foreach ($metadata as $entry) {
            if ($entry['id'] === $item['id']) {
                return $item + ['displayName'=>$entry['name'], 'alt'=>$entry['alt']];
            }
        }
        return $item;
    }
}
