<?php

namespace App\Support;

class InputRules
{
    public const NAME_REGEX = '/^[\pL\s\'\-\.]+$/u';

    public const PHONE_REGEX = '/^\+?[0-9]{7,15}$/';

    public const MAX_VOLUNTEER_SLOTS = 1000;

    /**
     * Validation rules for person names (letters including Ñ/ñ, spaces, hyphens, apostrophes, periods).
     *
     * @return array<int, string>
     */
    public static function personName(bool $required = true): array
    {
        return [
            $required ? 'required' : 'sometimes',
            'string',
            'min:2',
            'max:120',
            'regex:'.self::NAME_REGEX,
        ];
    }

    /**
     * Validation rules for individual structured name parts (first, middle, last).
     *
     * @return array<int, string>
     */
    public static function personNamePart(bool $required = true, int $max = 80): array
    {
        return [
            $required ? 'required' : 'sometimes',
            'nullable',
            'string',
            'min:1',
            "max:{$max}",
            'regex:'.self::NAME_REGEX,
        ];
    }

    /**
     * Validation rules for optional name extension (e.g., Jr., Sr., III).
     *
     * @return array<int, string>
     */
    public static function nameExtension(): array
    {
        return [
            'sometimes',
            'nullable',
            'string',
            'max:20',
            'regex:/^[\pL0-9\s\.\-]+$/u',
        ];
    }

    /**
     * Validation rules for normalized phone numbers (E.164 or PH mobile/landline digits only).
     *
     * @return array<int, string>
     */
    public static function phone(bool $required = true): array
    {
        return [
            $required ? 'required' : 'sometimes',
            'string',
            'regex:'.self::PHONE_REGEX,
        ];
    }

    /**
     * Validation rules for volunteer birthdate (18 to 120 years old in Asia/Manila).
     *
     * @return array<int, string>
     */
    public static function birthdate(bool $required = true): array
    {
        $manilaNow = now('Asia/Manila');

        return [
            $required ? 'required' : 'sometimes',
            'date',
            'before_or_equal:'.$manilaNow->copy()->subYears(18)->toDateString(),
            'after_or_equal:'.$manilaNow->copy()->subYears(120)->toDateString(),
        ];
    }

    /**
     * Strip spaces, dashes, and parentheses from a phone input while preserving a leading +.
     */
    public static function normalizePhone(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return preg_replace('/[\s\-\(\)]+/', '', trim($value)) ?? trim($value);
    }

    /**
     * Normalize email addresses to trimmed lowercase before uniqueness validation.
     */
    public static function normalizeEmail(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return strtolower(trim($value));
    }

    /**
     * Check whether a password contains the user's email address or email local-part (4+ chars).
     */
    public static function passwordContainsEmail(string $password, ?string $email): bool
    {
        if ($email === null) {
            return false;
        }

        $normalizedEmail = strtolower(trim($email));
        $normalizedPassword = strtolower($password);

        if ($normalizedEmail === '' || $normalizedPassword === '') {
            return false;
        }

        if (str_contains($normalizedPassword, $normalizedEmail)) {
            return true;
        }

        $localPart = explode('@', $normalizedEmail)[0] ?? '';

        return strlen($localPart) >= 4 && str_contains($normalizedPassword, $localPart);
    }
}
