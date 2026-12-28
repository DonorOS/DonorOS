<?php

declare(strict_types=1);

namespace Tests\Fixtures\Filament;

/**
 * Reads PHP source for the notices it sends. A Filament notice shows its
 * title and body as HTML, so a name or a message put into one must pass
 * through `e()` first, or a donor who types markup into a giving page has
 * it drawn in the workspace of whoever handles their record.
 */
final class NoticeText
{
    /**
     * The titles and bodies in the source that hold a variable and are not
     * wrapped in `e()`, each as "line: text".
     *
     * @return list<string>
     */
    public static function unescapedIn(string $source): array
    {
        if (! str_contains($source, 'Filament\\Notifications\\Notification')) {
            return [];
        }

        $tokens = token_get_all($source);
        $count = count($tokens);
        $found = [];
        $inNotice = false;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (is_array($token) && $token[0] === T_STRING && $token[1] === 'Notification' && self::text($tokens[$i + 1] ?? '') === '::') {
                $inNotice = true;
            }

            if ($token === ';') {
                $inNotice = false;
            }

            $name = $tokens[$i + 1] ?? null;

            if (! $inNotice || ! is_array($token) || $token[0] !== T_OBJECT_OPERATOR || ! is_array($name)
                || ! in_array($name[1], ['title', 'body'], true) || ($tokens[$i + 2] ?? null) !== '(') {
                continue;
            }

            [$argument, $holdsVariable] = self::argument($tokens, $i + 3);

            if ($holdsVariable && ! self::isEscaped($argument)) {
                $found[] = $name[2].': '.$name[1].'('.preg_replace('/\s+/', ' ', trim($argument)).')';
            }
        }

        return $found;
    }

    /**
     * The argument that starts at the token, and whether it holds a variable.
     *
     * @param  array<int, array{int, string, int}|string>  $tokens
     * @return array{string, bool}
     */
    private static function argument(array $tokens, int $from): array
    {
        $argument = '';
        $holdsVariable = false;
        $depth = 1;

        for ($i = $from, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];

            if (in_array($token, ['(', '[', '{'], true) || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            }

            if (in_array($token, [')', ']', '}'], true) && --$depth === 0) {
                break;
            }

            $holdsVariable = $holdsVariable || (is_array($token) && $token[0] === T_VARIABLE);
            $argument .= self::text($token);
        }

        return [$argument, $holdsVariable];
    }

    /**
     * Whether the whole argument is one call to `e()`.
     */
    private static function isEscaped(string $argument): bool
    {
        return preg_match('/^e\((.*)\)$/s', trim($argument), $inside) === 1
            && substr_count($inside[1], '(') === substr_count($inside[1], ')');
    }

    /**
     * @param  array{int, string, int}|string  $token
     */
    private static function text(array|string $token): string
    {
        return is_array($token) ? $token[1] : $token;
    }
}
