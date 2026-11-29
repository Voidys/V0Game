<?php
/**
 * Lists functions/methods whose body is longer than the limit (default 50 lines, token based) and exits with code 1 if there are any.
 * Pure data methods (body is a single `return [ ... ];`) are skipped: splitting a definition list helps nobody.
 * Usage: php tools/ci/long-methods-check.php <dir|file> [maxLines]
 */
$max = (int) ($argv[2] ?? 50);
$found = 0;
$it = is_file($argv[1]) ? [new SplFileInfo($argv[1])] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1]));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') continue;
    $t = token_get_all(file_get_contents($f));
    $n = count($t);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i]) || $t[$i][0] !== T_FUNCTION) continue;
        $name = '?'; $j = $i + 1;
        while ($j < $n && !(is_array($t[$j]) && $t[$j][0] === T_STRING) && $t[$j] !== '(') $j++;
        if (is_array($t[$j] ?? null)) $name = $t[$j][1];
        while ($j < $n && $t[$j] !== '{' && $t[$j] !== ';') $j++;
        if (($t[$j] ?? null) !== '{') continue;
        $start = null; $depth = 0;
        for ($k = $j; $k < $n; $k++) {
            if (is_array($t[$k]) && $start === null) $start = $t[$k][2];
            $c = is_array($t[$k]) ? $t[$k][1] : $t[$k];
            if ($c === '{' || (is_array($t[$k]) && in_array($t[$k][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $depth++;
            if ($c === '}') { $depth--; if ($depth === 0) break; }
        }
        $endLine = 0; for ($m = $k; $m >= 0; $m--) if (is_array($t[$m])) { $endLine = $t[$m][2]; break; }
        // measure the body (opening to closing brace): long signatures (promoted constructors) are not logic
        $startLine = 0; for ($m = $j; $m >= 0; $m--) if (is_array($t[$m])) { $startLine = $t[$m][2]; break; }
        $len = $endLine - $startLine;
        $body = [];
        for ($b = $j + 1; $b < $k; $b++) {
            if (!is_array($t[$b]) || !in_array($t[$b][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) $body[] = $t[$b];
        }
        $isData = $body !== [] && is_array($body[0]) && $body[0][0] === T_RETURN && end($body) === ';'
            && in_array($body[1] ?? null, ['['], true) && count(array_filter($body, fn ($x) => $x === ';')) === 1;
        if ($len > $max && !$isData) { echo "$len {$f}::$name:$startLine\n"; $found++; }
    }
}
exit($found > 0 ? 1 : 0);
