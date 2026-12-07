<?php

declare(strict_types=1);

/*
 * Minimal translation layer. The German text is the key: t('Kilometerstand') returns the English text
 * from src/lang/en.php when English is active, and the German text itself otherwise (also as fallback
 * for missing translations). Placeholders are written as {name}.
 */

const LANGUAGES = ['de' => 'Deutsch', 'en' => 'English'];
const LANGUAGE_COOKIE = 'lang';

/** Current language; set once per request with setLanguage() */
function lang(): string
{
    return $GLOBALS['__lang'] ?? 'de';
}

function setLanguage(string $language): void
{
    $GLOBALS['__lang'] = isset(LANGUAGES[$language]) ? $language : 'de';
    unset($GLOBALS['__translations']);
}

/**
 * Determines the language of a web request: ?lang= (stored in a cookie) > cookie >
 * configuration ('de' / 'en') > Accept-Language of the browser (with 'auto') > German.
 */
function detectLanguage(string $configured): string
{
    $requested = (string) ($_GET['lang'] ?? '');
    if (isset(LANGUAGES[$requested])) {
        setcookie(LANGUAGE_COOKIE, $requested, [
            'expires' => time() + 365 * 86400, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true,
        ]);
        return $requested;
    }
    $cookie = (string) ($_COOKIE[LANGUAGE_COOKIE] ?? '');
    if (isset(LANGUAGES[$cookie])) {
        return $cookie;
    }
    if (isset(LANGUAGES[$configured])) {
        return $configured;
    }
    // Accept-Language: "en-US,en;q=0.9,de;q=0.8" – take the supported language with the highest weight
    $best = ['de', -1.0];
    foreach (explode(',', (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $part) {
        if (!preg_match('/^\s*([a-z]{2})(?:-[A-Za-z0-9]+)?\s*(?:;\s*q=([0-9.]+))?/i', $part, $m)) {
            continue;
        }
        $code = strtolower($m[1]);
        $weight = isset($m[2]) ? (float) $m[2] : 1.0;
        if (isset(LANGUAGES[$code]) && $weight > $best[1]) {
            $best = [$code, $weight];
        }
    }
    return $best[0];
}

/** Translates a German text into the current language and fills in {placeholders} */
function t(string $text, array $params = []): string
{
    if (lang() !== 'de') {
        $GLOBALS['__translations'] ??= (static function (): array {
            $file = __DIR__ . '/lang/' . lang() . '.php';
            return is_file($file) ? require $file : [];
        })();
        $text = $GLOBALS['__translations'][$text] ?? $text;
    }
    if ($params) {
        $text = strtr($text, array_combine(
            array_map(static fn (string $k): string => '{' . $k . '}', array_keys($params)),
            array_map('strval', array_values($params)),
        ));
    }
    return $text;
}

/** BCP 47 locale for JavaScript (Intl, toLocaleString) */
function jsLocale(): string
{
    return lang() === 'en' ? 'en-GB' : 'de-DE';
}

/** Date format of the current language, optionally with time / seconds */
function dateFormat(bool $time = true, bool $seconds = false): string
{
    $date = lang() === 'en' ? 'd/m/Y' : 'd.m.Y';
    return $date . ($time ? ' H:i' . ($seconds ? ':s' : '') : '');
}

/** Link to the current page in another language (keeps the other query parameters) */
function languageUrl(string $language): string
{
    $query = $_GET;
    $query['lang'] = $language;
    unset($query['refresh']);
    return '?' . http_build_query($query);
}
