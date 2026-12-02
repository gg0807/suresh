<?php

declare(strict_types=1);

/**
 * Utility Functions (PHP 8.x)
 *
 * PHP 8 compatibility pass over the legacy PHP 5.x helpers. Function names, parameter names,
 * return shapes and the invoice math are unchanged; only removed/deprecated APIs were replaced.
 *
 * Known non-syntax issues intentionally left for their own tickets:
 *  - MED-103: calculate_invoice_total() taxes BEFORE insurance and allows a negative total_due
 *    (Finance must confirm the policy first).
 *  - PCI DSS / PII: log_crm_event() still writes the raw $context (CLAUDE.md rule 2).
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Trims user input.
 * PHP 8: get_magic_quotes_gpc() was removed (it always returned false since PHP 5.4),
 * so the stripslashes() branch could never run. (string) avoids the PHP 8.1 trim(null) deprecation.
 */
function sanitize_input(mixed $value): string
{
    return trim((string) $value);
}

/**
 * Validate email.
 * PHP 8: eregi() removed -> preg_match() with /i (case-insensitive) and /D (so $ matches only
 * at the very end, like POSIX $; plain PCRE $ would also accept a trailing newline).
 */
function validate_email_legacy(mixed $email): bool
{
    return preg_match('/^[a-z0-9._-]+@[a-z0-9.-]+\.[a-z]{2,6}$/iD', (string) $email) === 1;
}

/**
 * Validate phone number.
 * PHP 8: ereg() removed -> preg_match() with /D (POSIX-style end anchor).
 */
function validate_phone_legacy(mixed $phone): bool
{
    return preg_match('/^\+?[0-9\-]{7,18}$/D', (string) $phone) === 1;
}

/**
 * Parse comma-separated tags.
 * PHP 8: split() removed -> explode() (the pattern was a literal comma, so results are identical).
 *
 * @return list<string>
 */
function parse_tags_legacy(mixed $tag_string): array
{
    if (empty($tag_string)) {
        return [];
    }

    return explode(',', (string) $tag_string);
}

/**
 * Format tags list.
 * PHP 8: implode($pieces, $glue) argument order removed -> implode($glue, $pieces).
 *
 * @param array<int|string, scalar> $tags
 */
function format_tags_legacy(array $tags): string
{
    return implode(', ', $tags);
}

/**
 * Calculate invoice totals.
 *
 * PHP 8: "$discount_percent = 0" before the required $subtotal is deprecated (and was already
 * treated as required), so the dead default was removed. Parameter order, names, the TAX_RATE
 * default, every formula and every round() call are unchanged.
 *
 * BUSINESS BUG (Ticket MED-103) - deliberately NOT changed here: applies tax BEFORE deducting
 * insurance coverage and does not guard against a negative total_due.
 *
 * @return array{subtotal: float, discount_amount: float, insurance_coverage: float, tax_amount: float, total_due: float}
 */
function calculate_invoice_total(
    float $discount_percent,
    float $subtotal,
    float $insurance_coverage = 0,
    float $tax_rate = TAX_RATE
): array {
    $discount_amount = $subtotal * ($discount_percent / 100);
    $after_discount  = $subtotal - $discount_amount;
    $tax_amount      = round($after_discount * $tax_rate, 2);
    $total_due       = round($after_discount - $insurance_coverage + $tax_amount, 2);

    return [
        'subtotal'           => round($subtotal, 2),
        'discount_amount'    => round($discount_amount, 2),
        'insurance_coverage' => round($insurance_coverage, 2),
        'tax_amount'         => $tax_amount,
        'total_due'          => $total_due,
    ];
}

/**
 * Encrypt sensitive patient note.
 *
 * PHP 8: the mcrypt extension was removed in PHP 7.2. This is the OpenSSL equivalent of
 * mcrypt_encrypt(MCRYPT_RIJNDAEL_128, key, data, MCRYPT_MODE_CBC, iv):
 *   - 23-byte key NUL-padded to 24 bytes, as mcrypt did -> AES-192
 *   - same IV: first 16 chars of md5(key)
 *   - mcrypt-style NUL padding of the plaintext to the 16-byte block size
 * so the base64 output matches notes encrypted by mcrypt before PHP 5.6.
 *
 * The legacy "base64 only" fallback was removed: on PHP 8 it was the only reachable path and
 * stored the PII note in plain text. It now throws instead.
 *
 * Still weak by design (static key, static IV): replace in a separate security ticket.
 */
function encrypt_note_legacy(string $plaintext): string
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('OpenSSL extension is required to encrypt patient notes.');
    }

    $key = str_pad(LEGACY_CRYPTO_KEY, 24, "\0");
    $iv  = substr(md5(LEGACY_CRYPTO_KEY), 0, 16);

    $blockSize = 16;
    $padded = $plaintext;
    if (strlen($padded) % $blockSize !== 0) {
        $padded = str_pad($padded, (intdiv(strlen($padded), $blockSize) + 1) * $blockSize, "\0");
    }

    $cipher = openssl_encrypt($padded, 'aes-192-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
    if ($cipher === false) {
        throw new RuntimeException('Patient note encryption failed.');
    }

    return base64_encode($cipher);
}

/**
 * Application logger.
 * PCI DSS / PII HAZARD (Module 2) - NOT changed in this PHP 8 pass: logs raw context arrays
 * directly to disk without redacting national_id, card_number, or clinical notes.
 *
 * @param array<int|string, mixed> $context
 */
function log_crm_event(string $level, string $message, array $context = []): void
{
    $timestamp = date('Y-m-d H:i:s');
    $line = sprintf("[%s] [%s] %s %s\n", $timestamp, strtoupper($level), $message, json_encode($context));
    @file_put_contents(LOG_FILE, $line, FILE_APPEND);
}
