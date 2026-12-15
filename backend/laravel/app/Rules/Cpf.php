<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class Cpf implements ValidationRule
{
    public static function normalize(string $value): string
    {
        return str_replace(['.', '-'], '', $value);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = is_string($value) ? self::normalize($value) : '';

        if (!preg_match('/\A[0-9]{11}\z/', $digits) || $digits === str_repeat($digits[0], 11)) {
            $fail('Informe um CPF válido.');
            return;
        }

        for ($length = 9; $length <= 10; $length++) {
            $sum = 0;
            for ($index = 0; $index < $length; $index++) {
                $sum += (int) $digits[$index] * ($length + 1 - $index);
            }

            if ((int) $digits[$length] !== (($sum * 10) % 11) % 10) {
                $fail('Informe um CPF válido.');
                return;
            }
        }
    }
}
