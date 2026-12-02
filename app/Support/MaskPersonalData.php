<?php

namespace App\Support;

/**
 * EA-4 (D-13): free text a visitor typed can hold someone's personal details. Before a search question is stored, anything
 * that looks like an email address, a South African ID number, a phone number or a long run of digits is replaced, so the
 * log can still say what people look for without keeping who or what they typed about themselves.
 */
final class MaskPersonalData
{
    public static function text(string $text): string
    {
        $text = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text);
        // A South African ID number is 13 digits (YYMMDD SSSS C A Z), written with or without spaces.
        $text = (string) preg_replace('/(?<!\d)\d{2}[01]\d[0-3]\d[\s-]?\d{4}[\s-]?\d{3}(?!\d)/', '[id number]', $text);
        // A phone number: an optional + or 0, then nine or more digits in all, with spaces, dashes or brackets between.
        // Years and dates ("gdp 2025 2026", "2025-12-02") are left alone: it takes nine digits or more to read as a number.
        $text = (string) preg_replace_callback('/(?<![\w])\+?\(?\d[\d\s().\-]{7,}\d(?!\w)/', fn (array $m) => strlen((string) preg_replace('/\D/', '', $m[0])) >= 9 ? '[number]' : $m[0], $text);

        return $text;
    }
}
