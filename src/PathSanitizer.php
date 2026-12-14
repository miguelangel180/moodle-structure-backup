<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

final class PathSanitizer
{
    public function __construct(private int $maximumLength = 180)
    {
    }

    public function sanitize(string $name): string
    {
        $original = $name;
        $name = trim($name);
        $name = strtr($name, [
            'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ã' => 'A',
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a',
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Ö' => 'O', 'Õ' => 'O',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'Ñ' => 'N', 'ñ' => 'n', 'Ç' => 'C', 'ç' => 'c',
            'Ý' => 'Y', 'Ÿ' => 'Y', 'ý' => 'y', 'ÿ' => 'y',
            '“' => '', '”' => '', '„' => '', '«' => '', '»' => '',
            '"' => '', "'" => '', '`' => '',
        ]);

        if (function_exists('transliterator_transliterate')) {
            $transliterated = transliterator_transliterate('Any-Latin; Latin-ASCII', $name);
            if (is_string($transliterated)) {
                $name = $transliterated;
            }
        } elseif (function_exists('iconv')) {
            $transliterated = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
            if ($transliterated !== false) {
                $name = $transliterated;
            }
        }

        $name = preg_replace('/\s+/u', '_', $name) ?? '';
        $name = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $name) ?? '';
        $name = preg_replace('/_+/', '_', $name) ?? '';
        $name = preg_replace('/_?-_?/', '-', $name) ?? '';
        $name = trim($name, '_-');

        if ($name === '') {
            $name = 'sin_nombre';
        }

        if (strlen($name) > $this->maximumLength) {
            $hash = substr(sha1($original), 0, 8);
            $name = rtrim(substr($name, 0, $this->maximumLength - 9), '_-') . '_' . $hash;
        }

        return $name;
    }
}
