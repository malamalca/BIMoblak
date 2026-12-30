<?php
declare(strict_types=1);

namespace App\Lib;

final class PasswordPolicy
{
    public const MIN_LENGTH = 8;
    public const PATTERN = '(?=.*\p{Lu})(?=.*\p{Nd}).+';
    public const MESSAGE = 'Geslo mora imeti vsaj 8 znakov, eno veliko črko in eno številko.'
        . ' Največja dolžina je 72 bajtov.';

    /**
     * Check character requirements and the byte limit before hashing.
     */
    public static function accepts(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 72 && mb_strlen($value) >= self::MIN_LENGTH
            && preg_match('/^' . self::PATTERN . '$/uD', $value) === 1;
    }
}
