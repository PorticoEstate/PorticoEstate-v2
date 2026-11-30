<?php

namespace App\Validation\Constraints;

final class Mod11
{
    public static function valid(string $value): bool
    {
        $weight = 2;
        $sum = 0;
        for ($i = strlen($value) - 2; $i >= 0; --$i) {
            $sum += (int) $value[$i] * $weight;
            $weight = $weight === 7 ? 2 : $weight + 1;
        }
        $result = 11 - ($sum % 11);
        $result = $result === 11 ? 0 : $result;
        return $result == $value[strlen($value) - 1];
    }
}
